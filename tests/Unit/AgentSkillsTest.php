<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit;

use MonkeysLegion\Cli\Support\AgentSkills;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AgentSkillsTest extends TestCase
{
    private const string LIVE = '.agents/skills/monkeyslegion-live-component/SKILL.md';
    private string $fixture;
    private string $root;

    protected function setUp(): void
    {
        $this->fixture = realpath(sys_get_temp_dir()) . '/ml-skills-' . bin2hex(random_bytes(8));
        $this->root = $this->fixture . '/app';
        mkdir($this->root, recursive: true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->fixture);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $child) {
            $this->remove($path . '/' . $child);
        }
        rmdir($path);
    }

    public function testInstallsAllRecipesAndRerunDoesNotReplaceFiles(): void
    {
        $skills = new AgentSkills();
        $plans = $skills->plan($this->root);
        self::assertSame(['app'], array_values(array_diff(scandir($this->fixture), ['.', '..'])));
        self::assertDirectoryDoesNotExist($this->root . '/.agents');
        $results = $skills->apply($this->root, $plans);
        self::assertCount(6, $results);
        $inodes = [];
        foreach (['.agents', '.claude'] as $destination) {
            foreach (['live-component' => '#[Action]', 'authenticated-api' => 'PostPolicy', 'queued-outbox' => 'IdempotentHandler'] as $recipe => $example) {
                $name = "monkeyslegion-$recipe";
                $relative = "$destination/skills/$name/SKILL.md";
                $path = $this->root . '/' . $relative;
                self::assertSame('created', $results[$relative]);
                $content = file_get_contents($path);
                self::assertStringStartsWith("---\nname: $name\ndescription: ", $content);
                self::assertStringContainsString($example, $content);
                self::assertMatchesRegularExpression('/<!-- monkeyslegion:agent-skill:' . $name . ' sha256:[a-f0-9]{64} -->\n\z/', $content);
                $inodes[$path] = fileinode($path);
            }
        }
        self::assertSame(array_fill_keys(array_keys($results), 'unchanged'), $skills->apply($this->root, $skills->plan($this->root)));
        foreach ($inodes as $path => $inode) {
            clearstatcache(true, $path);
            self::assertSame($inode, fileinode($path));
        }
    }

    public function testUpdatesIntactOldCopyAndPreservesUserFiles(): void
    {
        $skills = new AgentSkills();
        $skills->apply($this->root, $skills->plan($this->root));
        $live = $this->root . '/' . self::LIVE;
        $installed = file_get_contents($live);
        $old = "---\nname: monkeyslegion-live-component\ndescription: Earlier bundled recipe.\n---\n";
        file_put_contents($live, $old . "\n<!-- monkeyslegion:agent-skill:monkeyslegion-live-component sha256:" . hash('sha256', $old) . " -->\n");
        chmod($live, 0640);
        $custom = '.agents/skills/monkeyslegion-authenticated-api/SKILL.md';
        $edited = '.claude/skills/monkeyslegion-queued-outbox/SKILL.md';
        $editedContent = file_get_contents($this->root . '/' . $edited) . "User notes.\n";
        file_put_contents($this->root . '/' . $custom, "# User recipe\r\n");
        file_put_contents($this->root . '/' . $edited, $editedContent);
        mkdir($this->root . '/.agents/skills/local-skill');
        file_put_contents($this->root . '/.agents/skills/local-skill/SKILL.md', 'Unrelated skill');
        file_put_contents(dirname($live) . '/notes.md', 'Companion file');

        $results = $skills->apply($this->root, $skills->plan($this->root));
        self::assertSame('updated', $results[self::LIVE]);
        self::assertSame($installed, file_get_contents($live));
        self::assertSame(0640, fileperms($live) & 0777);
        self::assertSame('preserved (user-owned or edited)', $results[$custom]);
        self::assertSame('preserved (user-owned or edited)', $results[$edited]);
        self::assertSame("# User recipe\r\n", file_get_contents($this->root . '/' . $custom));
        self::assertSame($editedContent, file_get_contents($this->root . '/' . $edited));
        self::assertSame('Unrelated skill', file_get_contents($this->root . '/.agents/skills/local-skill/SKILL.md'));
        self::assertSame('Companion file', file_get_contents(dirname($live) . '/notes.md'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function blockedPaths(): iterable
    {
        yield 'symlinked client root' => ['.claude', 'link'];
        yield 'symlinked skills directory' => ['.claude/skills', 'link'];
        yield 'symlinked recipe directory' => ['.claude/skills/monkeyslegion-live-component', 'link'];
        yield 'skill file symlink' => ['.claude/skills/monkeyslegion-live-component/SKILL.md', 'file-link'];
        yield 'dangling skill symlink' => ['.claude/skills/monkeyslegion-live-component/SKILL.md', 'dangling'];
        yield 'file where directory expected' => ['.claude/skills', 'file'];
        yield 'directory where file expected' => ['.claude/skills/monkeyslegion-live-component/SKILL.md', 'directory'];
    }

    #[DataProvider('blockedPaths')]
    public function testUnsafePathsFailPreflightWithoutWriting(string $relative, string $kind): void
    {
        $target = $this->fixture . '/outside';
        mkdir($target);
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), recursive: true);
        }
        if ($kind === 'file-link') {
            file_put_contents($target . '/original.md', 'External file');
        }
        match ($kind) {
            'link' => symlink($target, $path),
            'file-link' => symlink($target . '/original.md', $path),
            'dangling' => symlink($target . '/missing', $path),
            'file' => file_put_contents($path, 'leave me'),
            'directory' => mkdir($path),
        };
        try {
            (new AgentSkills())->plan($this->root);
            self::fail('Unsafe destination was accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($relative, $e->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->root . '/.agents');
        self::assertSame($kind === 'file-link' ? ['.', '..', 'original.md'] : ['.', '..'], scandir($target));
        if ($kind === 'file-link') {
            self::assertSame('External file', file_get_contents($target . '/original.md'));
        }
    }

    public function testFileCreatedAfterPreflightIsNotOverwritten(): void
    {
        $skills = new AgentSkills();
        $plans = $skills->plan($this->root);
        $path = $this->root . '/' . self::LIVE;
        mkdir(dirname($path), recursive: true);
        file_put_contents($path, 'New user file');
        try {
            $skills->apply($this->root, $plans);
            self::fail('Stale plan overwrote a user file');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('changed during sync', $e->getMessage());
        }
        self::assertSame('New user file', file_get_contents($path));
    }

    public function testComposerEntrypointInstallsAndUpdatesWithoutBoot(): void
    {
        $package = dirname(__DIR__, 2);
        mkdir($this->root . '/config');
        mkdir($this->root . '/vendor');
        file_put_contents($this->root . '/composer.json', '{}');
        file_put_contents($this->root . '/config/app.mlc', 'intentionally invalid config');
        file_put_contents($this->root . '/AGENTS.md', "# My project\n");
        file_put_contents($this->root . '/vendor/autoload.php', '<?php require ' . var_export($package . '/vendor/autoload.php', true) . ';');
        $proxy = $this->root . '/vendor/ml';
        file_put_contents($proxy, '<?php $GLOBALS["_composer_autoload_path"] = __DIR__ . "/autoload.php"; require '
            . var_export($package . '/bin/ml', true) . ';');

        [$code, $stdout, $stderr] = $this->cli($proxy, 'ai:install', '--help');
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('guidelines and skills', $stdout);
        self::assertDirectoryDoesNotExist($this->root . '/.claude');

        symlink($this->fixture, $this->root . '/.claude');
        [$code, , $stderr] = $this->cli($proxy, 'ai:install');
        self::assertSame(1, $code);
        self::assertStringContainsString('Refusing to manage', $stderr);
        self::assertSame("# My project\n", file_get_contents($this->root . '/AGENTS.md'));
        self::assertFileDoesNotExist($this->root . '/CLAUDE.md');
        unlink($this->root . '/.claude');

        file_put_contents($this->root . '/CLAUDE.md', '<!-- monkeyslegion:agent-guidelines:start -->');
        [$code, , $stderr] = $this->cli($proxy, 'ai:install');
        self::assertSame(1, $code);
        self::assertStringContainsString('Invalid MonkeysLegion markers', $stderr);
        self::assertDirectoryDoesNotExist($this->root . '/.agents');
        self::assertDirectoryDoesNotExist($this->root . '/.claude');
        unlink($this->root . '/CLAUDE.md');

        [$code, $stdout, $stderr] = $this->cli($proxy, 'ai:install');
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString(self::LIVE . ': created', $stdout);
        self::assertFileExists($this->root . '/' . self::LIVE);
        self::assertStringStartsWith("# My project\n", file_get_contents($this->root . '/AGENTS.md'));
        self::assertStringContainsString('`.agents/skills/`', file_get_contents($this->root . '/AGENTS.md'));
        self::assertStringContainsString('`.claude/skills/`', file_get_contents($this->root . '/CLAUDE.md'));
        self::assertDirectoryDoesNotExist($this->fixture . '/.agents');

        [$code, $stdout, $stderr] = $this->cli($proxy, 'ai:update');
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('AGENTS.md: unchanged', $stdout);
        self::assertStringContainsString(self::LIVE . ': unchanged', $stdout);
    }

    /** @return array{int, string, string} */
    private function cli(string ...$arguments): array
    {
        $process = proc_open([PHP_BINARY, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->fixture);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    }
}
