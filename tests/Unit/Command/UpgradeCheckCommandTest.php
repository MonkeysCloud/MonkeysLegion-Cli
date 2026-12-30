<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit\Command;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class UpgradeCheckCommandTest extends TestCase
{
    private const string SECRET = 'SYNTHETIC_UPGRADE_CHECK_PRIVATE';
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ml-upgrade-' . bin2hex(random_bytes(8));
        $this->write('config/app.mlc', "app {\n    name = \"Upgrade fixture\"\n}\n");
        $this->write('config/app.php', '<?php throw new RuntimeException("Unexpected bootstrap");');
        $package = dirname(__DIR__, 3);
        $this->write('vendor/autoload.php', '<?php require ' . var_export($package . '/vendor/autoload.php', true) . ';');
        // Exercise the package binary through the Composer proxy path, from outside the fixture.
        $this->write('vendor/bin/ml', '<?php $GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php"; require '
            . var_export($package . '/bin/ml', true) . ';');
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testMissingDefaultLogIsNotEvidenceOfNoRuntimeDeprecations(): void
    {
        $this->write('config/settings.example.mlc', "logging {\n    path = '/unused'\n}\n");
        [$exit, $output] = $this->invoke(['--fail-on-warning'], ['ML_AGENT_MODE' => '1']);
        self::assertSame(0, $exit);
        self::assertSame([
            'schema_version' => 1,
            'status' => 'ok',
            'deprecations_log' => 'missing',
            'findings' => [],
            'error' => null,
        ], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
        [$exit, $text] = $this->invoke(['--text'], ['ML_AGENT_MODE' => '1']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('runtime deprecations were not assessed', $text);
        self::assertDirectoryDoesNotExist($this->root . '/var');
    }

    public function testReportsCuratedConfigAndRecordedDeprecationsWithoutLeakingOrWriting(): void
    {
        $this->write('.env', 'LEGACY_LOG_PATH=' . self::SECRET . PHP_EOL);
        $this->write('config/logging.mlc', <<<'MLC'
            logging {
                path = ${LEGACY_LOG_PATH}
                max_files = 7
            }
            MLC);
        $this->write('config/middleware.mlc', <<<'MLC'
            middleware {
                global = ["MonkeysLegion\\Session\\Middleware\\VerifyCsrfToken"]
                aliases {
                    csrf = "MonkeysLegion\\Session\\Middleware\\VerifyCsrfToken"
                }
            }
            MLC);
        $this->write('config/database.php', '<?php throw new RuntimeException("Unexpected legacy config execution");');
        $log = 'var/logs/deprecations.log';
        $this->write($log, str_repeat(' ', 8193) . self::SECRET . "\n");
        $before = $this->snapshot();

        [$exit, $output] = $this->invoke(['--json', '--fail-on-warning']);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertSame('warnings', $report['status']);
        self::assertSame('recorded', $report['deprecations_log']);
        self::assertSame([
            'config.database.legacy_file',
            'config.logging.path',
            'config.logging.max_files',
            'config.middleware.global.legacy_csrf',
            'config.middleware.aliases.legacy_csrf',
            'deprecations.log',
        ], array_column($report['findings'], 'id'));
        [$exit, $text] = $this->invoke([]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('2.x upgrade checklist: 6 finding(s).', $text);
        self::assertStringContainsString('[ ] deprecations.log:', $text);
        self::assertSame($before, $this->snapshot());
    }

    public function testModernSettingsAndExplicitBlankLogHaveNoFindings(): void
    {
        $this->write('config/database.php', '<?php throw new RuntimeException("Unexpected legacy config execution");');
        $this->write('config/database.mlc', "database {\n    connections {\n        sqlite {\n            driver = 'sqlite'\n        }\n    }\n}\n");
        $this->write('config/middleware.mlc', <<<'MLC'
            middleware {
                aliases {
                    csrf = "MonkeysLegion\\Http\\Middleware\\SessionCsrfMiddleware"
                }
            }
            MLC);
        $this->write('local logs/captured.log', str_repeat(' ', 8193) . "\r\n\t");
        [$exit, $output] = $this->invoke(['--deprecations-log=local logs/captured.log', '--json']);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $exit);
        self::assertSame('empty', $report['deprecations_log']);
        self::assertSame([], $report['findings']);
    }

    public function testKnownDeprecationIsRecognizedAcrossChunksAndReportedOnce(): void
    {
        $notice = 'HttpBootstrap::run() is deprecated. Use Application::create()->run() instead.';
        $this->write('capture.log', str_repeat(' ', 8180) . "$notice " . self::SECRET . "\n$notice\n");
        [$exit, $output] = $this->invoke(['--json', '--deprecations-log=capture.log']);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $exit);
        self::assertSame('recorded', $report['deprecations_log']);
        self::assertSame(['deprecations.log', 'deprecations.framework.http_bootstrap'], array_column($report['findings'], 'id'));
        self::assertStringNotContainsString($notice, $output);
    }

    public function testMalformedSourceIsRedacted(): void
    {
        $this->write('config/invalid.mlc', self::SECRET . " = first\n" . self::SECRET . " = second\n");
        [$exit, $output] = $this->invoke(['--json']);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $exit);
        self::assertSame('error', $report['status']);
        self::assertSame('not_checked', $report['deprecations_log']);
        self::assertStringContainsString('Could not inspect source configuration', $report['error']);
    }

    public function testExplicitMissingAndNonFileLogsAreErrors(): void
    {
        foreach (['missing.log' => 'missing', 'config' => 'unreadable'] as $path => $status) {
            [$exit, $output] = $this->invoke(['--json', '--deprecations-log=' . $path]);
            $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(2, $exit);
            self::assertSame('error', $report['status']);
            self::assertSame($status, $report['deprecations_log']);
        }
    }

    public function testSymlinkOutsideProjectIsNotRead(): void
    {
        self::assertTrue(symlink(__FILE__, $this->root . '/outside.log'));
        [$exit, $output] = $this->invoke(['--json', '--deprecations-log=outside.log']);
        self::assertSame(2, $exit);
        self::assertSame('unreadable', json_decode($output, true, flags: JSON_THROW_ON_ERROR)['deprecations_log']);
    }

    /** @param list<string> $args */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsAreRedacted(array $args): void
    {
        [$exit, $output] = $this->invoke(['--json', ...$args]);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $exit);
        self::assertSame('error', $report['status']);
        self::assertStringStartsWith('Usage: ml upgrade:check', $report['error']);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function invalidArguments(): iterable
    {
        yield 'unknown' => [['--' . self::SECRET]];
        yield 'two formats' => [['--text']];
        yield 'duplicate' => [['--json']];
        yield 'two logs' => [['--deprecations-log=a', '--deprecations-log=b']];
        yield 'absolute' => [['--deprecations-log=/' . self::SECRET]];
        yield 'traversal' => [['--deprecations-log=logs/../' . self::SECRET]];
        yield 'wrapper' => [['--deprecations-log=php://stdin']];
        yield 'windows' => [['--deprecations-log=logs\\' . self::SECRET]];
    }

    /** @param list<string> $args @param array<string, string> $env @return array{int, string} */
    private function invoke(array $args, array $env = []): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=1', $this->root . '/vendor/bin/ml', 'upgrade:check', ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            sys_get_temp_dir(),
            $env,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertIsString($stdout);
        self::assertSame('', $stderr);
        self::assertStringNotContainsString(self::SECRET, $stdout);
        self::assertStringNotContainsString($this->root, $stdout);
        return [$exit, $stdout];
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, recursive: true);
        }
        file_put_contents($path, $content);
    }

    /** @return array<string, string|false> */
    private function snapshot(): array
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS));
        $hashes = [];
        foreach ($files as $file) {
            $hashes[$file->getPathname()] = hash_file('sha256', $file->getPathname());
        }
        ksort($hashes);
        return $hashes;
    }
}
