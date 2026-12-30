<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;
use MonkeysLegion\Cli\Support\IntrospectionOutput;
use MonkeysLegion\Cli\Support\SourceConfiguration;
use MonkeysLegion\Cli\Support\UpgradeChecks;
use MonkeysLegion\Mlc\Config;

#[CommandAttr('upgrade:check', 'Review 2.x configuration and recorded deprecations (use vendor/bin/ml)')]
final class UpgradeCheckCommand extends Command
{
    private const string USAGE = 'Usage: ml upgrade:check [--json|--text] [--fail-on-warning] [--deprecations-log=PROJECT_RELATIVE_PATH]';
    private const string DEFAULT_LOG = 'var/logs/deprecations.log';
    private const string LOG_OPTION = '--deprecations-log=';

    protected function handle(): int
    {
        return $this->run($_SERVER['argv'] ?? [], defined('ML_BASE_PATH') ? (string) ML_BASE_PATH : '');
    }

    /** @param list<string> $argv */
    public function run(array $argv, string $basePath): int
    {
        $args = array_slice($argv, 2);
        $json = IntrospectionOutput::wantsJson($args);
        $flags = [];
        $log = null;
        foreach ($args as $arg) {
            if (in_array($arg, ['--json', '--text', '--fail-on-warning'], true) && !isset($flags[$arg])) {
                $flags[$arg] = true;
                continue;
            }
            if ($log === null && str_starts_with($arg, self::LOG_OPTION)) {
                $path = substr($arg, strlen(self::LOG_OPTION));
                if (self::isRelativePath($path)) {
                    $log = $path;
                    continue;
                }
            }
            return $this->report($json, 'error', 'not_checked', [], 2, self::USAGE);
        }
        if (isset($flags['--json'], $flags['--text'])) {
            return $this->report($json, 'error', 'not_checked', [], 2, self::USAGE);
        }

        $findings = SourceConfiguration::inspect(
            $basePath,
            static fn (Config $config): array => UpgradeChecks::configuration($config, $basePath),
        );
        if ($findings === null) {
            return $this->report($json, 'error', 'not_checked', [], 2,
                'Could not inspect source configuration. Check that config/app.mlc and other source MLC files are readable and valid.');
        }

        $logEvidence = UpgradeChecks::deprecationsLog($basePath, $log ?? self::DEFAULT_LOG);
        $logStatus = $logEvidence['status'];
        if ($logStatus === 'unreadable' || ($logStatus === 'missing' && $log !== null)) {
            return $this->report($json, 'error', $logStatus, $findings, 2,
                'Could not read the deprecations log. Use a readable regular file inside the project.');
        }
        if ($logStatus === 'recorded') {
            $findings[] = UpgradeChecks::finding(
                'deprecations.log',
                'The dedicated deprecations log contains records.',
                'Review the log locally, prioritize actionable notices from the 2.x packages, and consult their upgrade notes. Older entries may already be resolved.',
            );
        }

        if ($logEvidence['http_bootstrap']) {
            $findings[] = UpgradeChecks::finding(
                'deprecations.framework.http_bootstrap',
                'The log contains the Framework HttpBootstrap::run() deprecation notice.',
                'If the entry point still uses HttpBootstrap, switch to Application::create(basePath: ...)->run() with the application root.',
            );
        }

        $hasWarnings = $findings !== [];
        return $this->report(
            $json,
            $hasWarnings ? 'warnings' : 'ok',
            $logStatus,
            $findings,
            $hasWarnings && isset($flags['--fail-on-warning']) ? self::FAILURE : self::SUCCESS,
        );
    }

    private static function isRelativePath(string $path): bool
    {
        // Reject absolute paths, wrappers, traversal and empty path components.
        return $path !== '' && preg_match('/[\x00-\x1f\x7f:\\\\]/', $path) === 0
            && array_intersect(explode('/', $path), ['', '.', '..']) === [];
    }

    /** @param list<array{id: string, message: string, recommendation: string}> $findings */
    private function report(bool $json, string $status, string $logStatus, array $findings, int $exit, ?string $error = null): int
    {
        if ($json) {
            IntrospectionOutput::json([
                'status' => $status,
                'deprecations_log' => $logStatus,
                'findings' => $findings,
                'error' => $error,
            ]);
        } else {
            if ($error !== null) {
                echo $error, PHP_EOL;
            } else {
                printf("2.x upgrade checklist: %d finding(s).\n", count($findings));
            }
            if ($logStatus === 'missing' && $error === null) {
                echo 'No default deprecations log found; runtime deprecations were not assessed.', PHP_EOL;
            } elseif ($logStatus === 'empty') {
                echo 'No records found in the selected deprecations log.', PHP_EOL;
            }
            foreach ($findings as $finding) {
                printf("[ ] %s: %s %s\n", $finding['id'], $finding['message'], $finding['recommendation']);
            }
        }
        return $exit;
    }
}
