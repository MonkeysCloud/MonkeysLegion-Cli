<?php
declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit;

use MonkeysLegion\Cli\Console\Prompts;
use PHPUnit\Framework\TestCase;

final class PromptsTest extends TestCase
{
    public function testNonInteractiveNeverReadsInput(): void
    {
        $prompts = new Prompts(false, static fn () => throw new \LogicException('Unexpected read'));
        self::assertSame('fallback', $prompts->text('Name', 'fallback'));
        self::assertFalse($prompts->confirm('Continue'));
        self::assertSame('b', $prompts->select('One', ['a', 'b'], 1));
        self::assertSame(['b', 'a'], $prompts->multiselect('Many', ['a', 'b'], [1, 0, 1]));
        self::assertSame('a', $prompts->search('Filter', ['a', 'b']));
    }

    public function testInteractiveAnswersAndFallbacks(): void
    {
        $answers = ['Jane', 'yes', '2', '1,0,1', 'blue', 'bogus', '5', null];
        $prompts = new Prompts(true, static function (string $prompt) use (&$answers): ?string {
            self::assertNotSame('', $prompt);
            return array_shift($answers);
        });
        self::assertSame('Jane', $prompts->text('Name'));
        self::assertTrue($prompts->confirm('Continue'));
        self::assertSame('c', $prompts->select('One', ['a', 'b', 'c']));
        self::assertSame(['b', 'a'], $prompts->multiselect('Many', ['a', 'b']));
        self::assertSame('Blue sky', $prompts->search('Color', ['Red', 'Blue sky']));
        self::assertSame('a', $prompts->select('One', ['a', 'b']));
        self::assertSame(['b'], $prompts->multiselect('Many', ['a', 'b'], [1]));
        self::assertSame('default', $prompts->text('Name', 'default'));
    }

    public function testInvalidDefaultsAreRejectedBeforeReading(): void
    {
        $prompts = new Prompts(true, static fn () => throw new \LogicException('Unexpected read'));
        $this->expectException(\InvalidArgumentException::class);
        $prompts->select('Pick', ['a'], 1);
    }
}
