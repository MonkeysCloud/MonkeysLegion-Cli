<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Support;

use MonkeysLegion\Env\Contracts\EnvRepositoryInterface;
use MonkeysLegion\Mlc\Config;

/** Production doctor rules shared by the detailed and summary reports. */
final class ProductionChecks
{
    /** @return list<array{id: string, status: string, message: string}> */
    public static function checks(Config $config, EnvRepositoryInterface $env): array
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

    public static function boolean(mixed $value): ?bool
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
    public static function check(string $id, string $status, string $message): array
    {
        return ['id' => $id, 'status' => $status, 'message' => $message];
    }
}
