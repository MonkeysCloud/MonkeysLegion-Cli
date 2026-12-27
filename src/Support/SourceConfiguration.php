<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Support;

use MonkeysLegion\Env\EnvManager;
use MonkeysLegion\Env\Loaders\DotenvLoader;
use MonkeysLegion\Env\Repositories\NativeEnvRepository;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Mlc\Loader;
use MonkeysLegion\Mlc\Parsers\MlcParser;
use RuntimeException;
use Throwable;

/** Read source MLC with the existing dotenv rules, without booting the application. */
final class SourceConfiguration
{
    /**
     * The callback must project only fields safe to report, never the raw source configuration.
     *
     * @template T
     * @param callable(Config, NativeEnvRepository): T $project
     * @return T|null Null on unreadable or invalid source.
     */
    public static function inspect(string $basePath, callable $project): mixed
    {
        $originalEnv = $_ENV;
        $originalServer = $_SERVER;

        // Parser diagnostics may contain raw values, keys or paths.
        set_error_handler(static function (int $severity): bool {
            if ((error_reporting() & $severity) === 0) {
                return true;
            }
            throw new RuntimeException('Source configuration could not be inspected.');
        });
        try {
            $dir = $basePath . '/config';
            if ($basePath === '' || !is_file($dir . '/app.mlc')) {
                return null;
            }
            $files = glob($dir . '/*.mlc', GLOB_ERR);
            if ($files === false) {
                return null;
            }
            $names = [];
            foreach ($files as $file) {
                $name = basename($file);
                if (!str_ends_with($name, '.example.mlc')) {
                    $names[] = $name;
                }
            }
            sort($names, SORT_STRING);

            // Dotenv's immutable loader reads superglobals; also expose exports when PHP
            // did not populate them (e.g. variables_order=GPCS). Never call putenv().
            $_ENV += array_diff_key(getenv(), $_SERVER);
            $env = new class extends NativeEnvRepository {
                public function set(string $key, string $value): void
                {
                    $_ENV[$key] = $value;
                    $_SERVER[$key] = $value;
                }
            };
            $parser = new MlcParser(new EnvManager(new DotenvLoader(), $env), $basePath);
            $config = (new Loader($parser, $dir))->load($names, useCache: false);

            return $project($config, $env);
        } catch (Throwable) {
            return null;
        } finally {
            $_ENV = $originalEnv;
            $_SERVER = $originalServer;
            restore_error_handler();
        }
    }
}
