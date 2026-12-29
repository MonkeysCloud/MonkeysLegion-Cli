<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use Composer\InstalledVersions;
use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;
use MonkeysLegion\Cli\Support\AgentGuidelines;
use MonkeysLegion\Cli\Support\AgentSkills;
use RuntimeException;

#[CommandAttr('ai:install', 'Install or refresh managed local agent guidelines and skills', aliases: ['ai:update'])]
final class AgentGuidelinesCommand extends Command
{
    public static function supports(?string $signature): bool
    {
        return in_array($signature, ['ai:install', 'ai:update'], true);
    }

    protected function handle(): int
    {
        return $this->run($_SERVER['argv'] ?? [], defined('ML_BASE_PATH') ? (string) ML_BASE_PATH : '');
    }

    /** @param list<string> $argv */
    public function run(array $argv, string $basePath): int
    {
        $usage = "Usage: ml ai:install|ai:update [--help]\nInstalls or refreshes local agent guidelines and skills.\n";
        $args = array_slice($argv, 2);
        if ($args === ['--help'] || $args === ['-h']) {
            fwrite(STDOUT, $usage);
            return 0;
        }
        if ($args !== []) {
            fwrite(STDERR, $usage);
            return 2;
        }

        $root = $basePath === '' ? false : realpath($basePath);
        if ($root === false || !is_file($root . '/composer.json') || !is_file($root . '/config/app.mlc')) {
            fwrite(STDERR, "Run this command through a MonkeysLegion application's Composer binary.\n");
            return 2;
        }

        $versions = [];
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            if (str_starts_with($package, 'monkeyscloud/monkeyslegion')) {
                $version = InstalledVersions::getPrettyVersion($package);
                if ($version !== null) {
                    $versions[$package] = $version;
                }
            }
        }
        try {
            $skills = new AgentSkills();
            $plan = $skills->plan($root);
            foreach ((new AgentGuidelines())->sync($root, $versions, DevMcpCommand::available()) as $name => $status) {
                fwrite(STDOUT, "$name: $status\n");
            }
            foreach ($skills->apply($root, $plan) as $name => $status) {
                fwrite(STDOUT, "$name: $status\n");
            }
        } catch (RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            return 1;
        }
        return 0;
    }
}
