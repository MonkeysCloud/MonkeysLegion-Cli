<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit\Command;

use MonkeysLegion\Cli\Command\MigrateLintCommand;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Entity\Scanner\EntityScanner;
use MonkeysLegion\Migration\Lint\MigrationLinter;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MigrateLintCommandTest extends TestCase
{
    private const string ENTITIES = __DIR__ . '/Fixtures/MigrationLint';

    public function testWarningsAreAdvisoryUnlessRequestedAndDatabaseRemainsUnchanged(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is required.');
        }

        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE lint_notes (id INTEGER PRIMARY KEY, legacy TEXT)');
        $pdo->exec("INSERT INTO lint_notes VALUES (1, 'keep')");
        $pdo->exec('CREATE TABLE unmanaged (id INTEGER PRIMARY KEY)');
        $pdo->exec('PRAGMA query_only = ON');
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('pdo')->willReturn($pdo);

        [$code, $report] = $this->report($db, ['--json']);
        self::assertSame(0, $code);
        self::assertSame(1, $report['schema_version']);
        self::assertSame('warnings', $report['status']);
        self::assertGreaterThan(0, $report['change_count']);
        self::assertContains('potential_lock', array_column($report['warnings'], 'code'));
        self::assertContains('drop_column', array_column($report['warnings'], 'code'));
        self::assertSame(['lint_notes'], array_values(array_unique(array_column($report['warnings'], 'table'))));
        self::assertSame(1, $this->report($db, ['--fail-on-warning', '--json'])[0]);
        self::assertSame('keep', $pdo->query('SELECT legacy FROM lint_notes')->fetchColumn());
        self::assertSame(0, $pdo->query('SELECT COUNT(*) FROM unmanaged')->fetchColumn());
    }

    public function testNewTableWithoutFindingsPassesStrictModeWithoutCreatingIt(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is required.');
        }

        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('PRAGMA query_only = ON');
        $db = $this->createStub(ConnectionInterface::class);
        $db->method('pdo')->willReturn($pdo);

        [$code, $report] = $this->report($db, ['--json', '--fail-on-warning']);
        self::assertSame(0, $code);
        self::assertSame(['schema_version' => 1, 'status' => 'ok', 'change_count' => 1, 'warnings' => []], $report);
        self::assertSame(0, $pdo->query('SELECT COUNT(*) FROM sqlite_master')->fetchColumn());
    }

    public function testRejectsMutationFlagsAndMissingEntitiesWithoutConnecting(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects(self::never())->method('pdo');
        self::assertSame(2, $this->report($db, ['--json', '--force'])[0]);
        self::assertSame(2, $this->report($db, ['--json', '--text'])[0]);
        self::assertSame([1, ['schema_version' => 1, 'status' => 'error', 'message' => 'No entities found in app/Entity.']],
            $this->report($db, ['--json'], self::ENTITIES . '/missing'));
    }

    public function testConnectionFailuresDoNotExposeExceptionDetails(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('pdo')->willThrowException(new RuntimeException('private connection details'));
        [$code, $report] = $this->report($db, ['--json']);
        self::assertSame(1, $code);
        self::assertSame('error', $report['status']);
        self::assertStringNotContainsString('private connection details', $report['message']);
    }

    /**
     * @param list<string> $args
     * @return array{int, array<string, mixed>}
     */
    private function report(ConnectionInterface $db, array $args, string $directory = self::ENTITIES): array
    {
        ob_start();
        try {
            $code = (new MigrateLintCommand($db, new EntityScanner(), new MigrationLinter()))->run($args, $directory);

            return [$code, json_decode((string) ob_get_contents(), true, flags: JSON_THROW_ON_ERROR)];
        } finally {
            ob_end_clean();
        }
    }
}
