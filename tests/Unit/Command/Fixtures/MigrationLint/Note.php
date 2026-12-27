<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Tests\Unit\Command\Fixtures\MigrationLint;

use MonkeysLegion\Entity\Attributes\Entity;
use MonkeysLegion\Entity\Attributes\Field;
use MonkeysLegion\Entity\Attributes\Id;

#[Entity(table: 'lint_notes')]
final class Note
{
    #[Id]
    #[Field(type: 'integer')]
    public int $id;

    #[Field(type: 'string', length: 60)]
    public string $title;
}
