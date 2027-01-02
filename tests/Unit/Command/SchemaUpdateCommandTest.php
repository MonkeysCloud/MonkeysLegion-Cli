<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit\Command;

use MonkeysLegion\Cli\Command\SchemaUpdateCommand;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Entity\Scanner\EntityScanner;
use MonkeysLegion\Migration\Diff\DiffPlan;
use MonkeysLegion\Migration\MigrationGenerator;
use PDO;
use ReflectionMethod;
use RuntimeException;
use PHPUnit\Framework\TestCase;

final class SchemaUpdateCommandTest extends TestCase
{
    public function testApplyStopsBeforeDdlWhenBackupCannotReadTheDatabase(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('sqlite');
        $pdo->method('query')->willThrowException(new RuntimeException('Fixture database unavailable'));
        $pdo->expects(self::never())->method('exec');
        $db = $this->createStub(ConnectionInterface::class);
        $db->method('pdo')->willReturn($pdo);
        $command = new SchemaUpdateCommand($db, new EntityScanner(), new MigrationGenerator($db));

        $apply = new ReflectionMethod($command, 'applyChanges');
        self::assertSame(SchemaUpdateCommand::FAILURE, $apply->invoke($command, new DiffPlan()));
    }
}
