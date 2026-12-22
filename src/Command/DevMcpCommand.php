<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use Composer\InstalledVersions;
use Mcp\Server\Builder;
use Mcp\Server\Transport\StdioTransport;
use MonkeysLegion\Cli\Support\DevMcpTools;
use MonkeysLegion\Config\ConfigLoader;
use MonkeysLegion\Env\Repositories\NativeEnvRepository;
use MonkeysLegion\Mcp\Protocol\ServerInfo;
use MonkeysLegion\Mcp\Server\McpServer;
use MonkeysLegion\Mcp\Transport\SdkStdioAdapter;
use MonkeysLegion\Router\ControllerScanner;
use Throwable;

final class DevMcpCommand
{
    private const array DEV_ENVIRONMENTS = ['local', 'dev', 'development'];

    public static function available(): bool
    {
        return class_exists(SdkStdioAdapter::class) && class_exists(StdioTransport::class)
            && method_exists(Builder::class, 'add') && class_exists(ConfigLoader::class)
            && class_exists(ControllerScanner::class);
    }

    /** @param list<string> $argv */
    public function run(array $argv, string $basePath): int
    {
        $args = array_slice($argv, 2);
        if ($args === ['--help'] || $args === ['-h']) {
            fwrite(STDOUT, "Usage: ml mcp:dev\n");
            return 0;
        }
        $root = $basePath === '' ? false : realpath($basePath);
        if ($args !== [] || $root === false || !is_file($root . '/config/app.mlc') || !self::available()) {
            fwrite(STDERR, "Run ml mcp:dev in an installed MonkeysLegion app with MCP 2 and the PHP MCP SDK.\n");
            return 2;
        }

        $exported = getenv('APP_ENV');
        if ($exported !== false && !in_array($exported, self::DEV_ENVIRONMENTS, true)) {
            fwrite(STDERR, "ml mcp:dev requires a local development environment.\n");
            return 2;
        }

        // Never let configuration diagnostics corrupt the JSON-RPC stream.
        ini_set('display_errors', 'stderr');
        ob_start();
        try {
            $config = ConfigLoader::loadMlc($root . '/config', useCache: false);
            $env = (new NativeEnvRepository())->get('APP_ENV', 'production');
            if (!in_array($env, self::DEV_ENVIRONMENTS, true)
                || !in_array($config->getString('app.env'), self::DEV_ENVIRONMENTS, true)) {
                fwrite(STDERR, "ml mcp:dev requires a local development environment.\n");
                return 2;
            }

            $version = InstalledVersions::getPrettyVersion('monkeyscloud/monkeyslegion') ?? 'unknown';
            $registry = new McpServer(new ServerInfo('monkeyslegion-dev', '1.0.0'));
            (new DevMcpTools($root, $version))->register($registry);
        } catch (Throwable) {
            fwrite(STDERR, "Could not prepare the MonkeysLegion development MCP server.\n");
            return 1;
        } finally {
            ob_end_clean();
        }
        try {
            (new SdkStdioAdapter())->run($registry);
        } catch (Throwable) {
            fwrite(STDERR, "The development MCP server stopped unexpectedly.\n");
            return 1;
        }
        return 0;
    }
}
