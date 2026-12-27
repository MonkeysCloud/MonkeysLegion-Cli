<?php
declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit\Command;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Phase3GeneratorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ml-makers-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->root . '/vendor', 0700, true));
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        file_put_contents($this->root . '/vendor/autoload.php', '<?php return require ' . var_export($autoload, true) . ';');
        file_put_contents($this->root . '/run.php', <<<'PHP'
            <?php
            declare(strict_types=1);

            define('ML_BASE_PATH', __DIR__);
            require __DIR__ . '/vendor/autoload.php';

            $container = (new MonkeysLegion\DI\ContainerBuilder())->build();
            exit((new MonkeysLegion\Cli\CliKernel($container))->run($argv));
            PHP);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{list<string>, array<string, list<string>>, string}> */
    public static function generators(): iterable
    {
        yield 'repository' => [['make:repository', 'sales-order'], [
            'app/Repository/SalesOrderRepository.php' => [
                'use MonkeysLegion\Query\Repository\EntityRepository;',
                "\$table = 'sales_order'", '\App\Entity\SalesOrder::class',
            ],
        ], ''];
        yield 'repository with explicit table' => [['make:repository', 'PersonRepository', '--table=people'], [
            'app/Repository/PersonRepository.php' => ["\$table = 'people'", '\App\Entity\Person::class'],
        ], ''];
        yield 'live' => [['make:live', 'Dashboard/ActiveUsers'], [
            'app/Live/Dashboard/ActiveUsers.php' => [
                'namespace App\Live\Dashboard;', 'extends \MonkeysLegion\Live\LiveComponent',
                "\$this->view('live.dashboard.active-users')", '#[\MonkeysLegion\Live\Attributes\Action]',
            ],
            'resources/views/live/dashboard/active-users.ml.php' => ['{{ $count }}', 'ml:click="increment()"'],
        ], ''];
        yield 'MCP tool' => [['make:mcp-tool', 'FormatTextTool'], [
            'app/Mcp/FormatTextTool.php' => [
                'use MonkeysLegion\Mcp\Attributes\McpTool;', "#[McpTool(name: 'format_text'",
                '#[McpParam(', 'return trim($text);',
            ],
        ], ''];
        yield 'Apex agent' => [['make:agent', 'TextSummarizer'], [
            'app/Agent/TextSummarizerAgent.php' => [
                'use MonkeysLegion\Apex\AI;', 'use MonkeysLegion\Apex\Agent\Agent;',
                'create(AI $ai): Agent', 'new Agent(', "name: 'text-summarizer'",
            ],
        ], ''];
        yield 'entity and implicit repository' => [['make:entity', 'SalesOrder', '--fields=label:string'], [
            'app/Entity/SalesOrder.php' => ['#[Entity]', '$label'],
            'app/Repository/SalesOrderRepository.php' => [
                'MonkeysLegion\Query\Repository\EntityRepository', "\$table = 'sales_order'",
            ],
        ], ''];
        yield 'controller' => [['make:controller', 'SalesOrder', '--api'], [
            'app/Controller/SalesOrderController.php' => ["#[Route('POST'"],
        ], ''];
        yield 'job (CLI fallback)' => [['make:job', 'ProcessOrder'], [
            'app/Job/ProcessOrderJob.php' => ['public function handle(): void'],
        ], "\n"];
        yield 'listener' => [['make:listener', 'SendReceipt'], [
            'app/Listener/SendReceiptListener.php' => ['public function __invoke(OrderPlaced $event): void'],
        ], "OrderPlaced\n"];
        yield 'policy' => [['make:policy', 'SalesOrder'], [
            'app/Policy/SalesOrderPolicy.php' => ['public function view(mixed $user, SalesOrder $model): bool'],
        ], ''];
        yield 'test' => [['make:test', 'SalesOrder', '--unit'], [
            'tests/Unit/SalesOrderTest.php' => ['namespace Tests\Unit;', 'extends TestCase'],
        ], ''];
    }

    /** @param list<string> $args @param array<string, list<string>> $outputs */
    #[DataProvider('generators')]
    public function testGeneratesLintableScaffoldsThroughKernel(array $args, array $outputs, string $input): void
    {
        [$code, $stdout, $stderr] = $this->invoke($args, $input);
        self::assertSame(0, $code, $stdout . $stderr);
        self::assertSame('', $stderr);
        foreach ($outputs as $path => $fragments) {
            $file = $this->root . '/' . $path;
            self::assertFileExists($file);
            $contents = (string) file_get_contents($file);
            foreach ($fragments as $fragment) {
                self::assertStringContainsString($fragment, $contents, $path);
            }
            if (!str_ends_with($path, '.ml.php')) {
                [$status, $output, $errors] = $this->runPhp(['-l', $file]);
                self::assertSame(0, $status, $output . $errors);
            }
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function invalidInputs(): iterable
    {
        yield 'missing agent' => [['make:agent', '']];
        yield 'reserved agent' => [['make:agent', 'StringAgent']];
        yield 'digit-prefixed agent' => [['make:agent', '9Writer']];
        yield 'reserved entity' => [['make:entity', 'Class', '--fields=name:string']];
        yield 'repository traversal' => [['make:repository', '../User']];
        yield 'repository suffix alone' => [['make:repository', 'Repository']];
        yield 'table missing value' => [['make:repository', 'User', '--table']];
        yield 'invalid table' => [['make:repository', 'User', "--table=bad'table"]];
        yield 'tool namespace' => [['make:mcp-tool', 'App\\MyTool']];
        yield 'tool newline' => [['make:mcp-tool', "MyTool\n"]];
        yield 'live traversal' => [['make:live', 'Dashboard/../Stats']];
        yield 'live empty segment' => [['make:live', 'Dashboard//Stats']];
        yield 'live reserved class' => [['make:live', 'Dashboard/Parent']];
    }

    /** @param list<string> $args */
    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidInputWithoutCreatingDirectories(array $args): void
    {
        [$code, , $stderr] = $this->invoke($args);
        self::assertSame(1, $code);
        self::assertNotSame('', $stderr);
        self::assertDirectoryDoesNotExist($this->root . '/app');
        self::assertDirectoryDoesNotExist($this->root . '/resources');
    }

    /** @return iterable<string, array{list<string>, string, ?string}> */
    public static function existingOutputs(): iterable
    {
        yield 'repository' => [['make:repository', 'User'], 'app/Repository/UserRepository.php', null];
        yield 'agent' => [['make:agent', 'Writer'], 'app/Agent/WriterAgent.php', null];
        yield 'tool' => [['make:mcp-tool', 'FormatText'], 'app/Mcp/FormatTextTool.php', null];
        yield 'live view' => [['make:live', 'Admin/Stats'], 'resources/views/live/admin/stats.ml.php', 'app/Live/Admin/Stats.php'];
        yield 'live component' => [['make:live', 'Admin/Stats'], 'app/Live/Admin/Stats.php', 'resources/views/live/admin/stats.ml.php'];
    }

    /** @param list<string> $args */
    #[DataProvider('existingOutputs')]
    public function testDoesNotOverwriteOrCreateOtherOutput(array $args, string $existing, ?string $other): void
    {
        $file = $this->fixture($existing, 'preserve me');
        [$code, , $stderr] = $this->invoke($args);
        self::assertSame(1, $code);
        self::assertStringContainsString('File already exists: ' . $existing, $stderr);
        self::assertSame('preserve me', file_get_contents($file));
        if ($other !== null) {
            self::assertFileDoesNotExist($this->root . '/' . $other);
        }
    }

    public function testLiveRollsBackFirstFileWhenSecondDirectoryIsBlocked(): void
    {
        $blocked = $this->fixture('resources/views', 'not a directory');
        [$code, , $stderr] = $this->invoke(['make:live', 'Counter']);
        self::assertSame(1, $code);
        self::assertStringContainsString('Cannot create directory for: resources/views/live/counter.ml.php', $stderr);
        self::assertFileDoesNotExist($this->root . '/app/Live/Counter.php');
        self::assertSame('not a directory', file_get_contents($blocked));
    }

    public function testEntityPreservesRepositoryCreatedSeparately(): void
    {
        $repo = $this->fixture('app/Repository/PersonRepository.php', 'existing repository');
        [$code, $stdout, $stderr] = $this->invoke(['make:entity', 'Person', '--fields=name:string']);
        self::assertSame(0, $code, $stdout . $stderr);
        self::assertFileExists($this->root . '/app/Entity/Person.php');
        self::assertSame('existing repository', file_get_contents($repo));
    }

    private function fixture(string $relative, string $content): string
    {
        $path = $this->root . '/' . $relative;
        self::assertTrue(mkdir(dirname($path), 0700, true));
        self::assertSame(strlen($content), file_put_contents($path, $content));
        return $path;
    }

    /** @param list<string> $args @return array{int, string, string} */
    private function invoke(array $args, string $input = ''): array
    {
        return $this->runPhp([$this->root . '/run.php', ...$args], $input);
    }

    /** @param list<string> $args @return array{int, string, string} */
    private function runPhp(array $args, string $input = ''): array
    {
        $proc = proc_open([PHP_BINARY, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        self::assertIsResource($proc);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        self::assertIsString($stdout);
        self::assertIsString($stderr);
        return [$exit, $stdout, $stderr];
    }
}
