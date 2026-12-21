<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Support;

use RuntimeException;

final class AgentGuidelines
{
    private const string START = '<!-- monkeyslegion:agent-guidelines:start -->';
    private const string END = '<!-- monkeyslegion:agent-guidelines:end -->';

    /**
     * @param array<string, string> $versions
     * @return array<string, string>
     */
    public function sync(string $root, array $versions): array
    {
        $plans = [];
        foreach (['AGENTS.md', 'CLAUDE.md'] as $name) {
            $path = $root . '/' . $name;
            if (is_link($path) || (file_exists($path) && !is_file($path))) {
                throw new RuntimeException("Refusing to manage $name: expected a regular file.");
            }
            $exists = is_file($path);
            $before = $exists ? @file_get_contents($path) : '';
            $mode = $exists ? @fileperms($path) : null;
            if ($before === false || $mode === false) {
                throw new RuntimeException("Could not read $name.");
            }
            $plans[$name] = [$before, $this->render($name, $before, $versions), $mode];
        }

        $results = [];
        foreach ($plans as $name => [$before, $after, $mode]) {
            if ($before === $after) {
                $results[$name] = 'unchanged';
                continue;
            }
            $this->replace($root, $name, $after, $mode);
            $results[$name] = $mode === null ? 'created' : 'updated';
        }
        return $results;
    }

    /** @param array<string, string> $versions */
    private function render(string $name, string $before, array $versions): string
    {
        $eol = str_contains($before, "\r\n") ? "\r\n" : "\n";
        $lines = [self::START, '## MonkeysLegion project guidance', '',
            '- Follow the project’s instructions outside this generated block.',
            '- Keep controllers thin and use services and repositories for business logic and persistence.',
            '- Use attribute routes and run the project’s tests before proposing changes.', '',
            '### Installed MonkeysLegion packages', ''];
        ksort($versions, SORT_STRING);
        foreach ($versions as $package => $version) {
            if (!preg_match('/\Amonkeyscloud\/monkeyslegion(?:-[a-z0-9-]+)?\z/', $package)
                || !preg_match('/\A[A-Za-z0-9._\/+\-]+\z/', $version)) {
                continue;
            }
            $lines[] = "- `$package` `$version`" . match ($package) {
                'monkeyscloud/monkeyslegion-auth' => ': Use the existing guards and policies for protected routes.',
                'monkeyscloud/monkeyslegion-queue' => ': Use the project’s existing queue configuration and test job behavior.',
                'monkeyscloud/monkeyslegion-router' => ': Match existing route groups, names, and middleware conventions.',
                default => '',
            };
        }
        $lines[] = self::END;
        $block = implode($eol, $lines);

        $starts = substr_count($before, self::START);
        $ends = substr_count($before, self::END);
        if ($starts === 0 && $ends === 0) {
            $separator = $before === '' ? '' : (str_ends_with($before, "\n") ? $eol : $eol . $eol);
            return $before . $separator . $block . $eol;
        }
        $pattern = '~^' . preg_quote(self::START, '~') . '\r?\n.*?^' . preg_quote(self::END, '~') . '(?=\r?\n|\z)~ms';
        if ($starts !== 1 || $ends !== 1 || preg_match($pattern, $before, $match, PREG_OFFSET_CAPTURE) !== 1) {
            throw new RuntimeException("Invalid MonkeysLegion markers in $name; repair them before retrying.");
        }
        return substr_replace($before, $block, $match[0][1], strlen($match[0][0]));
    }

    private function replace(string $root, string $name, string $content, ?int $mode): void
    {
        $tmp = @tempnam($root, '.ml-agent-');
        if ($tmp === false) {
            throw new RuntimeException("Could not stage $name.");
        }
        try {
            if (dirname($tmp) !== $root || @file_put_contents($tmp, $content) !== strlen($content)
                || !@chmod($tmp, $mode === null ? (0666 & ~umask()) : ($mode & 0777))
                || !@rename($tmp, $root . '/' . $name)) {
                throw new RuntimeException("Could not write $name.");
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
