<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NewCommandTest extends TestCase
{
    /** @return iterable<string, array{list<string>, string, string}> */
    public static function releasedKits(): iterable
    {
        yield 'default' => [[], 'api', 'monkeyscloud/monkeyslegion-starter-api'];
        yield 'api' => [['--kit=api'], 'api', 'monkeyscloud/monkeyslegion-starter-api'];
        yield 'live' => [['--kit=live'], 'live', 'monkeyscloud/monkeyslegion-starter-live'];
        yield 'inertia' => [['--kit=inertia'], 'inertia', 'monkeyscloud/monkeyslegion-starter-inertia'];
    }

    /** @param list<string> $flags */
    #[DataProvider('releasedKits')]
    public function testInstallerUsesReleasedPackageAndEmitsOneJsonResult(array $flags, string $kit, string $package): void
    {
        [$status, $report, $stderr, $files] = $this->invoke(['demo', ...$flags]);
        self::assertSame(0, $status, $stderr);
        self::assertSame(['ok' => true, 'message' => 'Project created.', 'kit' => $kit, 'directory' => 'demo'], $report);
        self::assertSame(['installed' => $package], $files);
        self::assertStringContainsString('composer output', $stderr);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function invalidArguments(): iterable
    {
        yield 'unknown kit' => [['demo', '--kit=unknown'], 'Unknown starter kit'];
        yield 'duplicate kit' => [['demo', '--kit=api', '--kit=live'], 'Usage:'];
        yield 'missing name' => [['--no-interaction'], 'Provide a new directory name'];
        yield 'path instead of name' => [['../demo'], 'Provide a new directory name'];
    }

    /** @param list<string> $args */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsDoNotCreateProject(array $args, string $message): void
    {
        [$status, $report, $stderr, $files] = $this->invoke($args);
        self::assertSame(1, $status);
        self::assertFalse($report['ok']);
        self::assertStringContainsString($message, $report['message']);
        self::assertSame('', $stderr);
        self::assertNull($files);
    }

    public function testExistingDirectoryIsNotChanged(): void
    {
        [$status, $report, $stderr, $files] = $this->invoke(['demo'], existing: true);
        self::assertSame(1, $status);
        self::assertFalse($report['ok']);
        self::assertSame('', $stderr);
        self::assertSame(['keep' => 'original'], $files);
    }

    public function testComposerFailureKeepsPartialProjectForInspection(): void
    {
        [$status, $report, $stderr, $files] = $this->invoke(['demo', '--kit=live'], fail: true);
        self::assertSame(1, $status);
        self::assertFalse($report['ok']);
        self::assertSame('live', $report['kit']);
        self::assertSame('demo', $report['directory']);
        self::assertStringContainsString('composer output', $stderr);
        self::assertSame(['installed' => 'monkeyscloud/monkeyslegion-starter-live'], $files);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, array<string, mixed>, string, ?array<string, string>}
     */
    private function invoke(array $arguments, bool $existing = false, bool $fail = false): array
    {
        $dir = sys_get_temp_dir() . '/ml-new-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        $target = $dir . '/demo';
        $fake = $dir . '/composer';
        try {
            if ($existing) {
                mkdir($target, 0700);
                file_put_contents($target . '/keep', 'original');
            }
            file_put_contents($fake, '#!' . PHP_BINARY . "\n<?php\n" . <<<'PHP'
            if (array_slice($argv, 1, 4) !== ['create-project', '--no-interaction', '--prefer-dist', '--stability=stable']
                || $argc !== 7 || $argv[6] !== getcwd() . '/demo' || !is_dir($argv[6])) {
                exit(9);
            }
            echo 'composer output';
            file_put_contents($argv[6] . '/installed', $argv[5]);
            exit(getenv('FAIL_INSTALL') === 'yes' ? 1 : 0);
            PHP);
            chmod($fake, 0700);
            // Use the real entry point from a working directory that has no application.
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__, 2) . '/bin/ml', 'new', ...$arguments, '--json'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $dir,
                ['PATH' => $dir . ':/usr/bin:/bin', 'FAIL_INSTALL' => $fail ? 'yes' : 'no'],
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);

            $files = is_dir($target) ? [] : null;
            foreach (glob($target . '/*') ?: [] as $file) {
                $files[basename($file)] = (string) file_get_contents($file);
            }
            $report = json_decode($stdout, true);
            self::assertIsArray($report, $stderr . $stdout);
            return [$status, $report, $stderr, $files];
        } finally {
            foreach (glob($target . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($target)) {
                rmdir($target);
            }
            if (is_file($fake)) {
                unlink($fake);
            }
            rmdir($dir);
        }
    }
}
