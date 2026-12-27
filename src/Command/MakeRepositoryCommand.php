<?php
declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;

#[CommandAttr('make:repository', 'Generate a Query repository for an entity')]
final class MakeRepositoryCommand extends Command
{
    use NewMakerFiles;

    protected function handle(): int
    {
        $name = $this->makerClassName($this->argument(0) ?? $this->ask('Entity name (e.g., SalesOrder):'));
        $entity = $name === null ? null : $this->makerClassName($this->removeSuffix($name, 'Repository'));
        if ($entity === null) {
            return $this->fail('A valid entity class name is required.');
        }

        // Matches EntitySchemaBuilder for entities without an explicit table mapping.
        $table = $this->option('table', $this->toSnakeCase($entity));
        if (!is_string($table) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $table) !== 1) {
            return $this->fail('--table must be a single SQL identifier (e.g., sales_orders).');
        }

        return $this->writeNewMakerFiles([
            "app/Repository/{$entity}Repository.php" => self::stub($entity, $table),
        ]);
    }

    /** @internal Used by make:entity to keep its automatic repository in sync. */
    public static function stub(string $entity, string $table): string
    {
        return <<<PHP
            <?php
            declare(strict_types=1);

            namespace App\\Repository;

            use MonkeysLegion\\Query\\Repository\\EntityRepository;

            /** @extends EntityRepository<\\App\\Entity\\{$entity}> */
            final class {$entity}Repository extends EntityRepository
            {
                protected string \$table = '{$table}';
                protected string \$entityClass = \\App\\Entity\\{$entity}::class;
            }

            PHP;
    }
}
