<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;

#[CommandAttr('new', 'Create a MonkeysLegion project from a released starter kit')]
final class NewCommand extends Command
{
    private const array KITS = [
        'api' => 'monkeyscloud/monkeyslegion-starter-api',
        'live' => 'monkeyscloud/monkeyslegion-starter-live',
        'inertia' => 'monkeyscloud/monkeyslegion-starter-inertia',
    ];

    protected function handle(): int
    {
        $args = array_slice($GLOBALS['argv'] ?? [], 2);
        $json = in_array('--json', $args, true);
        $interactive = !$json && !in_array('--no-interaction', $args, true) && stream_isatty(STDIN);
        $project = null;
        $kit = null;
        foreach ($args as $arg) {
            if (in_array($arg, ['--json', '--no-interaction'], true)) {
                continue;
            }
            if (str_starts_with($arg, '--kit=') && $kit === null) {
                $kit = substr($arg, 6);
            } elseif (!str_starts_with($arg, '-') && $project === null) {
                $project = $arg;
            } else {
                return $this->result($json, false, 'Usage: ml new <name> [--kit=api|live|inertia] [--json] [--no-interaction]');
            }
        }

        if ($project === null && $interactive) {
            fwrite(STDERR, 'Project directory name: ');
            $project = trim((string) fgets(STDIN));
        }
        if ($project === null || preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}\z/', $project) !== 1) {
            return $this->result($json, false, 'Provide a new directory name using letters, numbers, dashes or underscores.');
        }
        if ($kit === null && $interactive) {
            fwrite(STDERR, 'Starter kit: api, live or inertia [api]: ');
            $choice = trim((string) fgets(STDIN));
            $kit = $choice === '' ? null : $choice;
        }
        $kit ??= 'api';
        $package = self::KITS[$kit] ?? null;
        if ($package === null) {
            return $this->result($json, false, 'Unknown starter kit. Choose api, live or inertia.');
        }
        if (!function_exists('proc_open')) {
            return $this->result($json, false, 'Running Composer requires PHP proc_open.', $kit, $project);
        }
        $directory = getcwd();
        if ($directory === false) {
            return $this->result($json, false, 'Could not resolve the working directory.', $kit, $project);
        }
        $target = $directory . DIRECTORY_SEPARATOR . $project;
        // Reserve the directory atomically. Never overwrite or delete an existing path.
        if (!@mkdir($target, 0755)) {
            return $this->result($json, false, 'The project directory exists or could not be created.', $kit, $project);
        }

        $process = @proc_open(
            ['composer', 'create-project', '--no-interaction', '--prefer-dist', '--stability=stable', $package, $target],
            [0 => STDIN, 1 => $json ? STDERR : STDOUT, 2 => STDERR],
            $pipes,
            $directory,
        );
        if (!is_resource($process) || proc_close($process) !== 0) {
            return $this->result($json, false, 'Composer failed. The project directory was left in place for inspection.', $kit, $project);
        }

        return $this->result($json, true, 'Project created.', $kit, $project);
    }

    private function result(bool $json, bool $ok, string $message, ?string $kit = null, ?string $project = null): int
    {
        if ($json) {
            echo json_encode(['ok' => $ok, 'message' => $message, 'kit' => $kit, 'directory' => $project], JSON_THROW_ON_ERROR), PHP_EOL;
        } elseif ($ok) {
            $this->info($message . ' Run: cd ' . $project);
        } else {
            fwrite(STDERR, $message . PHP_EOL);
        }
        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
