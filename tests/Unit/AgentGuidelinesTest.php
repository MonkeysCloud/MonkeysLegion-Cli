<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit;

use MonkeysLegion\Cli\Support\AgentGuidelines;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AgentGuidelinesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ml-agent-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        $this->root = realpath($this->root) ?: $this->root;
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->root) ?: [], ['.', '..']) as $file) {
            unlink($this->root . '/' . $file);
        }
        rmdir($this->root);
    }

    public function testSyncPreservesUserTextPermissionsAndLineEndings(): void
    {
        $path = $this->root . '/AGENTS.md';
        file_put_contents($path, "# User notes\r\nKeep this.");
        chmod($path, 0640);
        $service = new AgentGuidelines();
        $versions = ['monkeyscloud/monkeyslegion-auth' => '2.3.1'];
        self::assertSame(['AGENTS.md' => 'updated', 'CLAUDE.md' => 'created'], $service->sync($this->root, $versions));
        file_put_contents($path, "User footer\r\n", FILE_APPEND);
        self::assertSame(['AGENTS.md' => 'unchanged', 'CLAUDE.md' => 'unchanged'], $service->sync($this->root, $versions));
        $service->sync($this->root, ['monkeyscloud/monkeyslegion-auth' => '2.3.2']);
        $text = (string) file_get_contents($path);
        self::assertStringStartsWith("# User notes\r\nKeep this.\r\n", $text);
        self::assertStringEndsWith("User footer\r\n", $text);
        self::assertStringNotContainsString("\n", str_replace("\r\n", '', $text));
        self::assertStringContainsString('`2.3.2`', $text);
        self::assertStringNotContainsString('`2.3.1`', $text);
        clearstatcache(true, $path);
        self::assertSame(0640, fileperms($path) & 0777);
    }

    public function testMcpRegistrationPreservesExistingJsonAndIsIdempotent(): void
    {
        $path = $this->root . '/.mcp.json';
        $existing = '"custom":{"env":{"NUMBER":9999999999999999999999}}';
        file_put_contents($path, '{"nested":{"mcpServers":{}}, "mcpServers":{' . $existing . '}}');
        $service = new AgentGuidelines();
        self::assertSame('updated', $service->sync($this->root, [], true)['.mcp.json']);
        $text = (string) file_get_contents($path);
        self::assertStringContainsString($existing, $text);
        $parsed = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['vendor/bin/ml', 'mcp:dev'], $parsed['mcpServers']['monkeyslegion-dev']['args']);
        self::assertSame('unchanged', $service->sync($this->root, [], true)['.mcp.json']);
        self::assertSame($text, file_get_contents($path));
    }

    public function testDoesNotOverwriteAnExistingDevEntry(): void
    {
        $path = $this->root . '/.mcp.json';
        $text = '{"mcpServers":{"monkeyslegion-dev":{"command":"user-owned"}}}';
        file_put_contents($path, $text);
        self::assertSame('unchanged', (new AgentGuidelines())->sync($this->root, [], true)['.mcp.json']);
        self::assertSame($text, file_get_contents($path));
    }

    public function testMalformedMcpConfigPreventsGuidelineWrites(): void
    {
        file_put_contents($this->root . '/.mcp.json', '{"mcpServers":[]}');
        try {
            (new AgentGuidelines())->sync($this->root, [], true);
            self::fail('Expected invalid mcpServers type to be rejected');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('.mcp.json', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->root . '/AGENTS.md');
    }

    public function testMalformedSecondFilePreventsWritingFirstFile(): void
    {
        file_put_contents($this->root . '/CLAUDE.md', '<!-- monkeyslegion:agent-guidelines:start -->');
        try {
            (new AgentGuidelines())->sync($this->root, []);
            self::fail('Expected malformed markers to be rejected');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Invalid MonkeysLegion markers in CLAUDE.md', $e->getMessage());
        }
        self::assertFileDoesNotExist($this->root . '/AGENTS.md');
    }

    public function testRejectsSymlinksAndDoesNotTouchTheirTargets(): void
    {
        $target = $this->root . '/original';
        file_put_contents($target, 'unchanged');
        symlink($target, $this->root . '/CLAUDE.md');
        try {
            (new AgentGuidelines())->sync($this->root, []);
            self::fail('Expected symlink to be rejected');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('expected a regular file', $e->getMessage());
        }
        self::assertSame('unchanged', file_get_contents($target));
        self::assertFileDoesNotExist($this->root . '/AGENTS.md');
    }
}
