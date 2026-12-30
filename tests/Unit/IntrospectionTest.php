<?php
declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit;

use MonkeysLegion\Cli\Command\AboutCommand;
use MonkeysLegion\Cli\Command\OpcacheStatusCommand;
use PHPUnit\Framework\TestCase;

final class IntrospectionTest extends TestCase
{
    public function testAboutReadsOnlySourceAndDoesNotExposeRawConfig(): void
    {
        $root = sys_get_temp_dir() . '/ml-about-' . bin2hex(random_bytes(8));
        mkdir($root . '/config', 0700, true);
        mkdir($root . '/var/cache', 0700, true);
        $config = <<<'MLC'
            app {
                env = "development"
                debug = true
            }
            database {
                default = "primary"
                connections {
                    primary {
                        driver = "sqlite"
                    }
                }
            }
            cache {
                default = "primary"
                stores {
                    primary {
                        driver = "file"
                    }
                }
                views {
                    enabled = true
                }
            }
            queue {
                default = "redis"
            }
            mail {
                driver = "private-marker"
            }
            MLC;
        file_put_contents($root . '/config/app.mlc', $config);
        file_put_contents($root . '/config/app.php', '<?php throw new RuntimeException("Booted app");');
        file_put_contents($root . '/var/cache/config.compiled.php', '<?php throw new RuntimeException("Loaded cache");');
        $original = getenv('ML_AGENT_MODE');
        putenv('ML_AGENT_MODE=1');
        try {
            $beforeEnv = $_ENV;
            $beforeServer = $_SERVER;
            ob_start();
            $status = (new AboutCommand())->run(['ml', 'about'], $root);
            $raw = (string) ob_get_clean();
            self::assertSame(0, $status);
            self::assertSame($beforeEnv, $_ENV);
            self::assertSame($beforeServer, $_SERVER);
            self::assertStringNotContainsString('private-marker', $raw);
            $report = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(1, $report['schema_version']);
            self::assertSame('2.4', $report['framework_support']['baseline_minor']);
            self::assertContains($report['framework_support']['status'], [
                'unknown', 'outside_baseline_window', 'within_baseline_window', 'newer_than_baseline',
            ]);
            self::assertStringEndsWith('/docs/guides/support-windows.md', $report['framework_support']['policy_url']);
            self::assertSame('loaded', $report['source_config']);
            self::assertSame('development', $report['environment']);
            self::assertTrue($report['debug']);
            self::assertSame(['database' => 'sqlite', 'cache' => 'file', 'queue' => 'redis', 'mail' => 'unknown'], $report['drivers']);
            self::assertSame(['compiled_config_present' => true, 'views_enabled' => true], $report['cache']);
            self::assertSame('fail', $report['doctor']['status']);
        } finally {
            putenv($original === false ? 'ML_AGENT_MODE' : 'ML_AGENT_MODE=' . $original);
            foreach (['/config/app.php', '/config/app.mlc', '/var/cache/config.compiled.php'] as $file) {
                unlink($root . $file);
            }
            foreach (['/config', '/var/cache', '/var', ''] as $dir) {
                rmdir($root . $dir);
            }
        }
    }

    public function testOpcacheMachineOutputAndExitMatchRuntime(): void
    {
        ob_start();
        $status = (new OpcacheStatusCommand())->run(['ml', 'opcache:status', '--json']);
        $report = json_decode((string) ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['schema_version']);
        self::assertContains($report['status'], ['enabled', 'disabled', 'unavailable']);
        self::assertSame($report['status'] === 'enabled' ? 0 : 1, $status);
        self::assertArrayNotHasKey('scripts', $report);
        self::assertIsBool($report['preload_configured']);
    }
}
