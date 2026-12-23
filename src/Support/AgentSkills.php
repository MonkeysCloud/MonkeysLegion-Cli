<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Support;

use RuntimeException;

final class AgentSkills
{
    private const array DESTINATIONS = ['.agents', '.claude'];
    private const array NAMES = ['monkeyslegion-live-component', 'monkeyslegion-authenticated-api', 'monkeyslegion-queued-outbox'];
    private const string MARKER = '<!-- monkeyslegion:agent-skill:%s sha256:%s -->';

    /**
     * Preflight all destinations before the command writes guidelines or skills.
     *
     * @return array<string, array{before: ?string, mode: ?int, after: string, status: string}>
     */
    public function plan(string $root): array
    {
        $plans = [];
        foreach (self::NAMES as $name) {
            $recipe = @file_get_contents(__DIR__ . '/../../resources/agent-skills/' . $name . '/SKILL.md');
            if ($recipe === false || $recipe === '') {
                throw new RuntimeException("Could not load bundled skill $name.");
            }
            $after = $this->stamp($name, str_replace("\r\n", "\n", $recipe));
            foreach (self::DESTINATIONS as $destination) {
                $relative = "$destination/skills/$name/SKILL.md";
                [$before, $mode] = $this->inspect($root, $relative);
                $status = match (true) {
                    $before === null => 'created',
                    $before === $after => 'unchanged',
                    $this->isManaged($name, $before) => 'updated',
                    default => 'preserved (user-owned or edited)',
                };
                $plans[$relative] = compact('before', 'mode', 'after', 'status');
            }
        }
        return $plans;
    }

    /**
     * @param array<string, array{before: ?string, mode: ?int, after: string, status: string}> $plans
     * @return array<string, string>
     */
    public function apply(string $root, array $plans): array
    {
        $results = [];
        foreach ($plans as $relative => ['before' => $before, 'mode' => $mode, 'after' => $after, 'status' => $status]) {
            if ($status === 'created' || $status === 'updated') {
                $this->write($root, $relative, $before, $mode, $after);
            }
            $results[$relative] = $status;
        }
        return $results;
    }

    private function stamp(string $name, string $recipe): string
    {
        return $recipe . "\n" . sprintf(self::MARKER, $name, hash('sha256', $recipe)) . "\n";
    }

    private function isManaged(string $name, string $content): bool
    {
        $prefix = "\n<!-- monkeyslegion:agent-skill:$name sha256:";
        $offset = strrpos($content, $prefix);
        return $offset !== false && $content === $this->stamp($name, substr($content, 0, $offset));
    }

    /** @return array{?string, ?int} */
    private function inspect(string $root, string $relative, bool $createParents = false): array
    {
        // Only known pack paths may be written, even when applying a previously built plan.
        $parts = explode('/', $relative);
        if (count($parts) !== 4 || !in_array($parts[0], self::DESTINATIONS, true) || $parts[1] !== 'skills'
            || !in_array($parts[2], self::NAMES, true) || $parts[3] !== 'SKILL.md') {
            throw new RuntimeException('Invalid agent skill path.');
        }
        $directory = rtrim($root, '/');
        if ($directory === '' || $this->statMode($directory, 0040000) === null) {
            throw new RuntimeException('Invalid agent skills project root.');
        }
        foreach (array_slice($parts, 0, 3) as $part) {
            $directory .= '/' . $part;
            if ($this->statMode($directory, 0040000) !== null) {
                continue;
            }
            if (!$createParents) {
                return [null, null];
            }
            @mkdir($directory);
            if ($this->statMode($directory, 0040000) === null) {
                throw new RuntimeException("Could not create parent directory for $relative.");
            }
        }

        $path = $directory . '/SKILL.md';
        $mode = $this->statMode($path, 0100000);
        $content = $mode === null ? null : @file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Could not read $relative.");
        }
        return [$content, $mode];
    }

    /** @phpstan-impure Filesystem state can change between the preflight and the write. */
    private function statMode(string $path, int $type): ?int
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return null;
        }
        if (($stat['mode'] & 0170000) !== $type) {
            throw new RuntimeException("Refusing to manage $path: expected a real directory or regular file, not a symlink or special file.");
        }
        return $stat['mode'] & 0777;
    }

    private function write(string $root, string $relative, ?string $before, ?int $mode, string $after): void
    {
        if ($this->inspect($root, $relative, true) !== [$before, $mode]) {
            throw new RuntimeException("$relative changed during sync; rerun the command.");
        }
        $path = rtrim($root, '/') . '/' . $relative;
        $directory = dirname($path);
        $tmp = @tempnam($directory, '.ml-skill-');
        if ($tmp === false) {
            throw new RuntimeException("Could not stage $relative.");
        }
        try {
            if (dirname($tmp) !== $directory || @file_put_contents($tmp, $after) !== strlen($after)
                || !@chmod($tmp, $mode ?? (0666 & ~umask()))) {
                throw new RuntimeException("Could not stage $relative.");
            }
            if ($this->inspect($root, $relative) !== [$before, $mode]) {
                throw new RuntimeException("$relative changed during sync; rerun the command.");
            }
            // Same-directory atomic publication. A new file must never replace an existing path.
            if (!($before === null ? @link($tmp, $path) : @rename($tmp, $path))) {
                throw new RuntimeException("Could not write $relative.");
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
