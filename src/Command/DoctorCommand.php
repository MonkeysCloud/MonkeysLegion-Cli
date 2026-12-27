<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;
use MonkeysLegion\Cli\Support\IntrospectionOutput;
use MonkeysLegion\Cli\Support\ProductionChecks;
use MonkeysLegion\Cli\Support\SourceConfiguration;

#[CommandAttr('doctor', 'Check production deployment configuration (use vendor/bin/ml)')]
final class DoctorCommand extends Command
{
    private const string USAGE = 'Usage: ml doctor --env=production [--json|--text]';

    protected function handle(): int
    {
        return $this->run($_SERVER['argv'] ?? [], defined('ML_BASE_PATH') ? (string) ML_BASE_PATH : '');
    }

    /** @param list<string> $argv */
    public function run(array $argv, string $basePath): int
    {
        $args = array_slice($argv, 2);
        $json = IntrospectionOutput::wantsJson($args);
        sort($args);
        if (!in_array($args, [['--env=production'], ['--env=production', '--json'], ['--env=production', '--text']], true)) {
            return $this->report($json, 'error', 2, [ProductionChecks::check('usage', 'fail', self::USAGE)]);
        }

        $checks = SourceConfiguration::inspect($basePath, ProductionChecks::checks(...));

        if ($checks === null) {
            return $this->report($json, 'error', 2, [ProductionChecks::check(
                'config.source',
                'fail',
                'Could not inspect source configuration. Check that config/app.mlc and deployment config files are readable and valid.',
            )]);
        }

        $failed = in_array('fail', array_column($checks, 'status'), true);
        return $this->report($json, $failed ? 'fail' : 'pass', $failed ? self::FAILURE : self::SUCCESS, $checks);
    }

    /** @param list<array{id: string, status: string, message: string}> $checks */
    private function report(bool $json, string $status, int $exit, array $checks): int
    {
        if ($json) {
            IntrospectionOutput::json([
                'environment' => 'production',
                'status' => $status,
                'checks' => $checks,
            ]);
        } else {
            foreach ($checks as $check) {
                printf("[%s] %s: %s\n", strtoupper($check['status']), $check['id'], $check['message']);
            }
        }
        return $exit;
    }
}
