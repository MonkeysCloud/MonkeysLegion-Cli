<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Support;

use MonkeysLegion\Mlc\Config;

/** Curated checks for compatibility paths in the released 2.x providers. */
final class UpgradeChecks
{
    private const string LEGACY_CSRF = 'MonkeysLegion\\Session\\Middleware\\VerifyCsrfToken';
    private const string HTTP_BOOTSTRAP_NOTICE = 'HttpBootstrap::run() is deprecated. Use Application::create()->run() instead.';

    /** @return list<array{id: string, message: string, recommendation: string}> */
    public static function configuration(Config $config, string $basePath): array
    {
        $findings = [];
        // DatabaseProvider only falls back to PHP config when MLC has no connections.
        if (($config->get('database.connections') ?? []) === [] && is_file($basePath . '/config/database.php')) {
            $findings[] = self::finding(
                'config.database.legacy_file',
                'config/database.php is present without database.connections in source MLC.',
                'Move the connection definitions to database.connections in config/database.mlc. Review the default connection before retiring the PHP fallback.',
            );
        }

        // LoggerProvider still uses these shared defaults when not overridden by a rotating_file handler.
        foreach ([
            'path' => 'Review the effective log filename and set an explicit path on each rotating_file entry in logging.handlers if migrating to per-handler settings.',
            'max_files' => 'Set max_files on each rotating_file entry in logging.handlers if migrating to per-handler settings; preserve the intended retention.',
        ] as $key => $recommendation) {
            if ($config->has('logging.' . $key)) {
                $findings[] = self::finding(
                    'config.logging.' . $key,
                    "logging.$key is a supported shared fallback for rotating file handlers.",
                    $recommendation,
                );
            }
        }

        // SessionProvider keeps the legacy class ID as a container alias.
        foreach (['middleware.global', 'middleware.aliases'] as $key) {
            $entries = $config->get($key);
            // MLC 3.3 decodes JSON arrays but preserves backslashes in quoted scalars.
            $escaped = str_replace('\\', '\\\\', self::LEGACY_CSRF);
            if (is_array($entries) && (in_array(self::LEGACY_CSRF, $entries, true) || in_array($escaped, $entries, true))) {
                $findings[] = self::finding(
                    'config.' . $key . '.legacy_csrf',
                    "$key references the legacy VerifyCsrfToken middleware ID.",
                    'In applications using the framework SessionProvider, review switching the ID to MonkeysLegion\\Http\\Middleware\\SessionCsrfMiddleware. Verify custom bindings and CSRF exclusions first.',
                );
            }
        }

        return $findings;
    }

    /**
     * Read only a dedicated log inside the project. Match the published notice
     * literally; never return log payloads, paths or surrounding context.
     *
     * @return array{status: 'missing'|'empty'|'recorded'|'unreadable', http_bootstrap: bool}
     */
    public static function deprecationsLog(string $basePath, string $relativePath): array
    {
        $unreadable = ['status' => 'unreadable', 'http_bootstrap' => false];
        $root = realpath($basePath);
        if ($root === false) {
            return $unreadable;
        }

        $path = $root . '/' . $relativePath;
        $resolved = realpath($path);
        if ($resolved === false) {
            return is_link($path) || file_exists($path) ? $unreadable : ['status' => 'missing', 'http_bootstrap' => false];
        }
        if (!str_starts_with($resolved, rtrim($root, '/') . '/') || !is_file($resolved)) {
            return $unreadable;
        }

        $stream = @fopen($resolved, 'rb');
        if ($stream === false) {
            return $unreadable;
        }
        $hasRecords = false;
        $tail = '';
        try {
            while (!feof($stream)) {
                $chunk = @fread($stream, 8192);
                if ($chunk === false || ($chunk === '' && !feof($stream))) {
                    return $unreadable;
                }
                $hasRecords = $hasRecords || trim($chunk, " \t\n\r\v\f") !== '';
                $window = $tail . $chunk;
                if (str_contains($window, self::HTTP_BOOTSTRAP_NOTICE)) {
                    return ['status' => 'recorded', 'http_bootstrap' => true];
                }
                $tail = substr($window, 1 - strlen(self::HTTP_BOOTSTRAP_NOTICE));
            }
        } finally {
            fclose($stream);
        }
        return ['status' => $hasRecords ? 'recorded' : 'empty', 'http_bootstrap' => false];
    }

    /** @return array{id: string, message: string, recommendation: string} */
    public static function finding(string $id, string $message, string $recommendation): array
    {
        return compact('id', 'message', 'recommendation');
    }
}
