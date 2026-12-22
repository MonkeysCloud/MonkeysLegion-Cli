<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Support;

use FilesystemIterator;
use MonkeysLegion\Mcp\Server\McpServer;
use MonkeysLegion\Router\ControllerScanner;
use MonkeysLegion\Router\RouteCollection;
use MonkeysLegion\Router\Router;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final readonly class DevMcpTools
{
    public function __construct(private string $root, private string $version) {}

    public function register(McpServer $registry): void
    {
        $empty = ['type' => 'object', 'additionalProperties' => false];
        $registry->addTool('app_info', 'Return framework and PHP versions', $empty, fn (): array => [
            'framework_version' => $this->version,
            'php_version' => PHP_VERSION,
        ]);
        $registry->addTool('route_list', 'List attribute routes declared in app/Controller', $empty, $this->routes(...));
        $registry->addTool('docs_search', 'Find matching Markdown pages in the installed project docs', [
            'type' => 'object',
            'properties' => ['query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100]],
            'required' => ['query'],
            'additionalProperties' => false,
        ], fn (array $args): array => $this->docs($args['query']));
    }

    /** @return list<array{method:string,path:string,name:string}> */
    private function routes(): array
    {
        $directory = $this->root . '/app/Controller';
        if (!is_dir($directory) || is_link($directory)) {
            return [];
        }
        $collection = new RouteCollection();
        ob_start();
        try {
            (new ControllerScanner(new Router($collection)))->scan($directory);
        } finally {
            ob_end_clean();
        }
        return array_map(static fn ($route): array => [
            'method' => $route->method, 'path' => $route->path, 'name' => $route->name,
        ], array_slice($collection->all(), 0, 250));
    }

    /** @return array{framework_version:string,matches:list<string>} */
    private function docs(string $query): array
    {
        $directory = $this->root . '/docs';
        $matches = [];
        $query = trim($query);
        if ($query !== '' && is_dir($directory) && !is_link($directory)) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
            $files->setMaxDepth(5);
            $count = 0;
            foreach ($files as $file) {
                if (++$count > 500 || count($matches) >= 20) {
                    break;
                }
                if (!$file->isFile() || $file->isLink() || $file->getExtension() !== 'md') {
                    continue;
                }
                $path = $file->getPathname();
                $text = @file_get_contents($path, length: 65_536);
                if ($text !== false && stripos($text, $query) !== false) {
                    $matches[] = substr($path, strlen($this->root) + 1);
                }
            }
        }
        sort($matches, SORT_STRING);
        return ['framework_version' => $this->version, 'matches' => $matches];
    }
}
