<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class DoctorCommandTest extends TestCase
{
    private const string APP_CONFIG = <<<'MLC'
        app {
            env = ${APP_ENV:production}
            debug = ${APP_DEBUG:false}
            url = ${APP_URL:http://localhost:8000}
            key = ${APP_KEY}
        }
        auth {
            jwt_secret = ${JWT_SECRET}
        }
        session {
            cookie {
                secure = ${SESSION_COOKIE_SECURE:true}
            }
        }
        mail {
            driver = null
        }
        queue {
            default = "null"
        }
        MLC;

    private const string MARKER = 'SYNTHETIC_VALUE_NEVER_PRINT_THIS';

    public function testProductionPassesWithNonBlockingWarnings(): void
    {
        [$exit, $report, $stdout, $stderr] = $this->invoke(
            self::APP_CONFIG,
            "APP_ENV=local\nAPP_DEBUG=true\nAPP_URL=http://localhost:8000\n",
            [
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'APP_URL' => 'https://app.example.com/?ref=' . self::MARKER,
                'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
                'JWT_SECRET' => bin2hex(random_bytes(32)) . self::MARKER,
            ],
        );

        self::assertSame(0, $exit);
        self::assertSame(1, $report['schema_version']);
        self::assertSame('production', $report['environment']);
        self::assertSame('pass', $report['status']);
        self::assertSame([
            'app.env' => 'pass', 'app.debug' => 'pass', 'app.url' => 'pass', 'app.key' => 'pass',
            'auth.jwt_secret' => 'pass', 'session.cookie.secure' => 'pass',
            'mail.driver' => 'warn', 'queue.default' => 'warn',
        ], array_column($report['checks'], 'status', 'id'));
        self::assertSame('', $stderr);
        self::assertStringNotContainsString(self::MARKER, $stdout);
    }

    public function testProductionTargetDoesNotHideLocalDeploymentSettings(): void
    {
        [$exit, $report, $stdout, $stderr] = $this->invoke(self::APP_CONFIG, implode("\n", [
            'APP_ENV=local', 'APP_DEBUG=true', 'APP_URL=https://user:' . self::MARKER . '@app.example.com',
            'APP_KEY=' . self::MARKER, 'JWT_SECRET=short', 'SESSION_COOKIE_SECURE=false', '',
        ]));

        self::assertSame(1, $exit);
        self::assertSame('fail', $report['status']);
        self::assertSame([
            'app.env' => 'fail', 'app.debug' => 'fail', 'app.url' => 'fail', 'app.key' => 'fail',
            'auth.jwt_secret' => 'fail', 'session.cookie.secure' => 'fail',
            'mail.driver' => 'warn', 'queue.default' => 'warn',
        ], array_column($report['checks'], 'status', 'id'));
        self::assertSame('', $stderr);
        self::assertStringNotContainsString(self::MARKER, $stdout);
    }

    public function testConfigAndParserWarningsAreRedacted(): void
    {
        $config = self::APP_CONFIG . "\n" . self::MARKER . " = a\n" . self::MARKER . " = b\n";
        foreach ([[$config, ''], [self::APP_CONFIG, 'APP_KEY="' . self::MARKER], [null, '']] as [$mlc, $dotenv]) {
            [$exit, $report, $stdout, $stderr] = $this->invoke($mlc, $dotenv);
            self::assertSame(2, $exit);
            self::assertSame('error', $report['status']);
            self::assertSame(['config.source' => 'fail'], array_column($report['checks'], 'status', 'id'));
            self::assertStringNotContainsString(self::MARKER, $stdout);
            self::assertSame('', $stderr);
        }
    }

    public function testInvalidUsageDoesNotEchoArguments(): void
    {
        [$exit, $report, $stdout, $stderr] = $this->invoke(null, '', [], ['--env=' . self::MARKER, '--json']);
        self::assertSame(2, $exit);
        self::assertSame('error', $report['status']);
        self::assertSame(['usage' => 'fail'], array_column($report['checks'], 'status', 'id'));
        self::assertSame('', $stderr);
        self::assertStringNotContainsString(self::MARKER, $stdout);
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $args
     * @return array{int, array<string, mixed>, string, string}
     */
    private function invoke(
        ?string $config,
        string $dotenv,
        array $env = [],
        array $args = ['--env=production', '--json'],
    ): array {
        $dir = sys_get_temp_dir() . '/ml-doctor-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        try {
            mkdir($dir . '/config');
            mkdir($dir . '/vendor/bin', recursive: true);
            $root = dirname(__DIR__, 2);
            // Simulate a Composer proxy to exercise the real binary against the fixture, not the CLI checkout.
            file_put_contents($dir . '/vendor/autoload.php', '<?php require ' . var_export($root . '/vendor/autoload.php', true) . ';');
            file_put_contents($dir . '/vendor/bin/ml', '<?php $GLOBALS["_composer_autoload_path"] = __DIR__ . "/../autoload.php"; require '
                . var_export($root . '/bin/ml', true) . ';');
            // Neither local PHP providers nor cached PHP config should be loaded.
            file_put_contents($dir . '/config/app.php', '<?php throw new RuntimeException("Unexpected application bootstrap");');
            file_put_contents($dir . '/.env', $dotenv);
            if ($config !== null) {
                file_put_contents($dir . '/config/app.mlc', $config);
            }
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=1', $dir . '/vendor/bin/ml', 'doctor', ...$args],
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
            self::assertIsString($stderr);
            self::assertFileDoesNotExist($dir . '/var');
            return [$exit, json_decode($stdout, true, flags: JSON_THROW_ON_ERROR), $stdout, $stderr];
        } finally {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($dir);
        }
    }
}
