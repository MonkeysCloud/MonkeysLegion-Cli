<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use Composer\InstalledVersions;
use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;
use MonkeysLegion\Cli\Support\IntrospectionOutput;
use MonkeysLegion\Cli\Support\ProductionChecks;
use MonkeysLegion\Cli\Support\SourceConfiguration;
use MonkeysLegion\Database\Types\DatabaseDriver;
use MonkeysLegion\Env\Contracts\EnvRepositoryInterface;
use MonkeysLegion\Mlc\Config;
use PDO;

#[CommandAttr('about', 'Display framework, PHP, and source configuration information')]
final class AboutCommand extends Command
{
    protected function handle(): int
    {
        return $this->run($_SERVER['argv'] ?? [], defined('ML_BASE_PATH') ? (string) ML_BASE_PATH : (getcwd() ?: ''));
    }

    /** @return array{status: string, baseline_minor: string, policy_url: string} */
    private static function frameworkSupport(?string $version): array
    {
        // This is a shipped snapshot, not a network lookup. A later minor may
        // supersede the baseline without an update to an installed CLI.
        $status = 'unknown';
        if ($version !== null && preg_match('/^v?2\.(\d+)\.\d+$/D', $version, $matches) === 1) {
            $minor = (int) $matches[1];
            $status = match (true) {
                $minor < 4 => 'outside_baseline_window',
                $minor === 4 => 'within_baseline_window',
                default => 'newer_than_baseline',
            };
        }
        return [
            'status' => $status,
            'baseline_minor' => '2.4',
            'policy_url' => 'https://github.com/MonkeysCloud/MonkeysLegion-Skeleton/blob/main/docs/guides/support-windows.md',
        ];
    }

    /** @param list<string> $argv */
    public function run(array $argv, string $basePath): int
    {
        $args = array_slice($argv, 2);
        $json = IntrospectionOutput::wantsJson($args);
        if (!in_array($args, [[], ['--json'], ['--text']], true)) {
            $message = 'Usage: ml about [--json|--text]';
            if ($json) {
                IntrospectionOutput::json(['status' => 'error', 'message' => $message]);
            } else {
                $this->error($message);
            }
            return 2;
        }

        $extensions = [];
        foreach (['pdo', 'pdo_mysql', 'pdo_pgsql', 'pdo_sqlite', 'mbstring', 'openssl', 'curl', 'readline', 'sodium', 'pcov', 'xdebug'] as $ext) {
            $extensions[$ext] = extension_loaded($ext);
        }
        $pdoDrivers = class_exists(PDO::class) ? PDO::getAvailableDrivers() : [];
        sort($pdoDrivers, SORT_STRING);

        $source = SourceConfiguration::inspect($basePath, self::sourceSummary(...));
        $configPresent = $basePath !== '' && @is_file($basePath . '/var/cache/config.compiled.php');
        $packages = self::installedPackages();
        $framework = $packages['monkeyscloud/monkeyslegion'] ?? $packages['monkeyscloud/monkeyslegion-core'] ?? null;
        $report = [
            'framework_version' => $framework,
            'framework_support' => self::frameworkSupport($framework),
            'php' => [
                'version' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'os' => PHP_OS_FAMILY,
                'architecture' => php_uname('m'),
                'timezone' => date_default_timezone_get(),
                'memory_limit' => ini_get('memory_limit') ?: null,
                'max_execution_time_seconds' => (int) ini_get('max_execution_time'),
            ],
            'extensions' => $extensions,
            'packages' => (object) $packages,
            'source_config' => $source === null ? 'unavailable' : 'loaded',
            'environment' => $source['environment'] ?? null,
            'debug' => $source['debug'] ?? null,
            'drivers' => $source['drivers'] ?? array_fill_keys(['database', 'cache', 'queue', 'mail'], null),
            'pdo_drivers' => $pdoDrivers,
            'cache' => [
                'compiled_config_present' => $basePath === '' ? null : $configPresent,
                'views_enabled' => $source['views_enabled'] ?? null,
            ],
            'doctor' => $source['doctor'] ?? [
                'environment' => 'production', 'status' => 'unavailable', 'counts' => null,
            ],
        ];
        if ($json) {
            IntrospectionOutput::json($report);
        } else {
            $this->renderReport($report, $packages);
        }

        // About is informational; use doctor for a deployment gate.
        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private static function sourceSummary(Config $config, EnvRepositoryInterface $env): array
    {
        $counts = ['pass' => 0, 'warn' => 0, 'fail' => 0];
        foreach (ProductionChecks::checks($config, $env) as $check) {
            $counts[$check['status']]++;
        }

        $database = self::selectedDriver($config, 'database.default', 'database.connections');
        $databaseDriver = null;
        if (is_string($database)) {
            try {
                $databaseDriver = DatabaseDriver::fromString($database)->value;
            } catch (\InvalidArgumentException) {
                $databaseDriver = 'unknown';
            }
        }

        return [
            'environment' => self::label($config->get('app.env', $env->get('APP_ENV', 'production')),
                ['production', 'prod', 'development', 'dev', 'local', 'testing', 'test', 'staging', 'stage']),
            'debug' => ProductionChecks::boolean($config->get('app.debug', $env->get('APP_DEBUG', 'false'))),
            'drivers' => [
                'database' => $databaseDriver,
                'cache' => self::label(self::selectedDriver($config, 'cache.default', 'cache.stores'),
                    ['array', 'file', 'redis', 'memcached', 'null', 'chain']),
                'queue' => self::label($config->get('queue.default'), ['redis', 'database', 'null']),
                'mail' => self::label($config->get('mail.driver'), ['smtp', 'sendmail', 'mailgun', 'monkeys_mail', 'null']),
            ],
            'views_enabled' => ProductionChecks::boolean($config->get('cache.views.enabled')),
            'doctor' => ['environment' => 'production', 'status' => $counts['fail'] > 0 ? 'fail' : 'pass', 'counts' => $counts],
        ];
    }

    private static function selectedDriver(Config $config, string $selector, string $options): mixed
    {
        $name = $config->get($selector);
        $entries = $config->get($options);
        if (!is_string($name) || $name === '' || !is_array($entries)) {
            return null;
        }
        $entry = $entries[$name] ?? null;
        return is_array($entry) ? ($entry['driver'] ?? null) : null;
    }

    /** @param list<string> $allowed */
    private static function label(#[\SensitiveParameter] mixed $value, array $allowed): ?string
    {
        // Even a syntactically valid driver name might be a misconfigured secret.
        return $value === null ? null : (in_array($value, $allowed, true) ? $value : 'unknown');
    }

    /** @return array<string, string> */
    private static function installedPackages(): array
    {
        $packages = [];
        foreach (InstalledVersions::getInstalledPackages() as $name) {
            if (str_starts_with($name, 'monkeyscloud/') && ($version = InstalledVersions::getPrettyVersion($name)) !== null) {
                $packages[$name] = $version;
            }
        }
        ksort($packages, SORT_STRING);
        return $packages;
    }

    /** @param array<string, mixed> $report @param array<string, string> $packages */
    private function renderReport(array $report, array $packages): void
    {
        $this->newLine();
        $this->cliLine()->add('  MonkeysLegion Framework ', 'green', 'bold')
            ->add($report['framework_version'] ?? '', 'cyan')->print();
        $php = $report['php'];
        $this->table(['Setting', 'Value'], [
            ['Framework Support (offline)', $report['framework_support']['status']],
            ['Support Policy', $report['framework_support']['policy_url']],
            ['PHP Version', $php['version']],
            ['PHP SAPI', $php['sapi']],
            ['OS', $php['os'] . ' (' . $php['architecture'] . ')'],
            ['Timezone', $php['timezone']],
            ['Memory Limit', $php['memory_limit'] ?? 'unknown'],
            ['Max Execution', $php['max_execution_time_seconds'] . 's'],
            ['Source Configuration', $report['source_config']],
            ['Environment', $report['environment'] ?? 'unknown'],
            ['Debug Mode', self::onOff($report['debug'])],
        ]);

        $rows = [];
        foreach ($report['drivers'] as $service => $driver) {
            $rows[] = [ucfirst($service) . ' Driver', $driver ?? 'not detected'];
        }
        $doctor = $report['doctor'];
        $counts = $doctor['counts'];
        $rows[] = ['Available PDO Drivers', implode(', ', $report['pdo_drivers']) ?: 'none'];
        $rows[] = ['Compiled Config File', match ($report['cache']['compiled_config_present']) {
            true => 'present (not loaded)', false => 'absent', null => 'unknown',
        }];
        $rows[] = ['View Cache (configured)', self::onOff($report['cache']['views_enabled'])];
        $rows[] = ['Production Doctor (source only)', $counts === null ? 'unavailable' : sprintf(
            '%s (%d passed, %d warnings, %d failed)', strtoupper($doctor['status']), $counts['pass'], $counts['warn'], $counts['fail'],
        )];
        $this->newLine();
        $this->table(['Source/Local Diagnostics', 'Value'], $rows);

        $this->newLine();
        $extRows = [];
        foreach ($report['extensions'] as $ext => $loaded) {
            $extRows[] = [$ext, $loaded ? 'Loaded' : 'Not loaded'];
        }
        $this->table(['Extension', 'Status'], $extRows);
        if ($packages !== []) {
            $rows = [];
            foreach ($packages as $name => $version) {
                $rows[] = [$name, $version];
            }
            $this->newLine();
            $this->table(['Package', 'Version'], $rows);
        }
    }

    private static function onOff(?bool $enabled): string
    {
        return match ($enabled) { true => 'ON', false => 'OFF', null => 'unknown' };
    }
}
