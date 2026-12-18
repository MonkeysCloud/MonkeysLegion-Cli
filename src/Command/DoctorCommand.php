<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;
use MonkeysLegion\Env\EnvManager;
use MonkeysLegion\Env\Loaders\DotenvLoader;
use MonkeysLegion\Env\Repositories\NativeEnvRepository;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Mlc\Loader;
use MonkeysLegion\Mlc\Parsers\MlcParser;

#[CommandAttr('doctor', 'Check production deployment configuration (use vendor/bin/ml)')]
final class DoctorCommand extends Command
{
    private const string USAGE = 'Usage: ml doctor --env=production [--json]';

    protected function handle(): int
    {
        return $this->run($_SERVER['argv'] ?? [], defined('ML_BASE_PATH') ? (string) ML_BASE_PATH : '');
    }

    /** @param list<string> $argv */
    public function run(array $argv, string $basePath): int
    {
        $args = array_slice($argv, 2);
        $json = in_array('--json', $args, true);
        sort($args);
        if ($args !== ($json ? ['--env=production', '--json'] : ['--env=production'])) {
            return $this->report($json, 'error', 2, [self::check('usage', 'fail', self::USAGE)]);
        }

        // A parser warning or exception may contain a path, a key or a raw value.
        set_error_handler(static function (int $severity): bool {
            // Dotenv intentionally suppresses warnings while probing optional files.
            if ((error_reporting() & $severity) === 0) {
                return true;
            }
            throw new \RuntimeException('Source configuration could not be inspected.');
        });
        try {
            $env = new NativeEnvRepository();
            $config = self::loadConfig($basePath, $env);
            $checks = self::checks($config, $env);
        } catch (\Throwable) {
            $checks = null;
        } finally {
            restore_error_handler();
        }

        if ($checks === null) {
            return $this->report($json, 'error', 2, [self::check(
                'config.source',
                'fail',
                'Could not inspect source configuration. Check that config/app.mlc and deployment config files are readable and valid.',
            )]);
        }

        $failed = in_array('fail', array_column($checks, 'status'), true);
        return $this->report($json, $failed ? 'fail' : 'pass', $failed ? self::FAILURE : self::SUCCESS, $checks);
    }

    private static function loadConfig(string $basePath, NativeEnvRepository $env): Config
    {
        $dir = $basePath . '/config';
        if ($basePath === '' || !is_file($dir . '/app.mlc')) {
            throw new \RuntimeException('Missing source configuration.');
        }
        $files = glob($dir . '/*.mlc', GLOB_ERR);
        if ($files === false) {
            throw new \RuntimeException('Could not list source configuration.');
        }
        $names = [];
        foreach ($files as $file) {
            $name = basename($file, '.mlc');
            if (!str_ends_with($name, '.example')) {
                $names[] = $name;
            }
        }
        sort($names, SORT_STRING);

        $envManager = new EnvManager(new DotenvLoader(), $env);
        $parser = new MlcParser($envManager, $basePath);
        return (new Loader($parser, $dir))->load($names, useCache: false);
    }

    /** @return list<array{id: string, status: string, message: string}> */
    private static function checks(Config $config, NativeEnvRepository $env): array
    {
        $appEnv = $env->get('APP_ENV', 'production');
        $checks = [
            self::required('app.env', $appEnv === 'production' && $config->get('app.env', $appEnv) === 'production',
                'Production environment selected.', 'Set APP_ENV and app.env to production.'),
            self::required('app.debug', self::boolean($env->get('APP_DEBUG', 'false')) === false
                && self::boolean($config->get('app.debug', false)) === false,
                'Debug is off.', 'Disable APP_DEBUG and app.debug.'),
            self::required('app.url', self::isHttpsUrl($config->get('app.url')),
                'App URL uses HTTPS.', 'Configure an absolute HTTPS app.url without credentials.'),
            self::required('app.key', self::isAppKey($env->get('APP_KEY', null) ?? $config->get('app.key')),
                'App key format is valid.', 'Configure APP_KEY with 32 random bytes encoded as base64.'),
        ];

        if ($env->has('JWT_SECRET') || $config->has('auth.jwt_secret')) {
            $secret = $env->get('JWT_SECRET', null) ?? $config->get('auth.jwt_secret');
            $checks[] = self::required('auth.jwt_secret', is_string($secret) && strlen(trim($secret)) >= 32,
                'JWT secret meets the minimum length.', 'Configure JWT_SECRET with at least 32 bytes of random key material.');
        }
        if ($config->has('session') && self::boolean($config->get('session.enabled', true)) !== false) {
            $checks[] = self::required('session.cookie.secure', self::boolean($config->get('session.cookie.secure', true)) === true,
                'Session cookie is configured for HTTPS only.', 'Enable session.cookie.secure.');
        }
        foreach ([
            'mail.driver' => ['mail', 'Mail delivery is disabled; configure a delivery driver if this app sends mail.'],
            'queue.default' => ['queue', 'Queue delivery is disabled; configure a queue store if this app dispatches jobs.'],
        ] as $id => [$section, $message]) {
            if ($config->has($section) && in_array($config->get($id), [null, '', 'null'], true)) {
                $checks[] = self::check($id, 'warn', $message);
            }
        }

        return $checks;
    }

    private static function boolean(mixed $value): ?bool
    {
        if (!is_bool($value) && !is_int($value) && !is_string($value)) {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    private static function isHttpsUrl(#[\SensitiveParameter] mixed $value): bool
    {
        if (!is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $url = parse_url($value);
        return is_array($url) && strtolower($url['scheme'] ?? '') === 'https'
            && isset($url['host']) && !isset($url['user']) && !isset($url['pass']);
    }

    private static function isAppKey(#[\SensitiveParameter] mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $decoded = base64_decode(str_starts_with($value, 'base64:') ? substr($value, 7) : $value, true);
        return $decoded !== false && strlen($decoded) === 32;
    }

    /** @return array{id: string, status: string, message: string} */
    private static function required(string $id, bool $passed, string $pass, string $fail): array
    {
        return self::check($id, $passed ? 'pass' : 'fail', $passed ? $pass : $fail);
    }

    /** @return array{id: string, status: string, message: string} */
    private static function check(string $id, string $status, string $message): array
    {
        return ['id' => $id, 'status' => $status, 'message' => $message];
    }

    /** @param list<array{id: string, status: string, message: string}> $checks */
    private function report(bool $json, string $status, int $exit, array $checks): int
    {
        if ($json) {
            echo json_encode([
                'schema_version' => 1,
                'environment' => 'production',
                'status' => $status,
                'checks' => $checks,
            ], JSON_THROW_ON_ERROR), PHP_EOL;
        } else {
            foreach ($checks as $check) {
                printf("[%s] %s: %s\n", strtoupper($check['status']), $check['id'], $check['message']);
            }
        }
        return $exit;
    }
}
