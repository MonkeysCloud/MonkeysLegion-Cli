<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;
use MonkeysLegion\Cli\Support\IntrospectionOutput;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Entity\Scanner\EntityScanner;
use MonkeysLegion\Migration\Lint\MigrationLinter;
use MonkeysLegion\Migration\Lint\MigrationWarning;
use MonkeysLegion\Migration\MigrationGenerator;
use Throwable;

#[CommandAttr('migrate:lint', 'Review the entity-to-database migration plan without applying it')]
final class MigrateLintCommand extends Command
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly EntityScanner $scanner,
        private readonly MigrationLinter $linter,
    ) {
        parent::__construct();
    }

    protected function handle(): int
    {
        $base = defined('ML_BASE_PATH') ? (string) ML_BASE_PATH : (getcwd() ?: '.');

        /** @var list<string> $argv */
        $argv = $_SERVER['argv'] ?? [];

        return $this->run(array_slice($argv, 2), $base . '/app/Entity');
    }

    /** @param list<string> $args Arguments after the command name. */
    public function run(array $args, string $entityDir): int
    {
        $json = IntrospectionOutput::wantsJson($args);
        if (array_diff($args, ['--json', '--text', '--fail-on-warning']) !== []
            || count($args) !== count(array_unique($args))
            || (in_array('--json', $args, true) && in_array('--text', $args, true))) {
            return $this->fail($json, 'Usage: ml migrate:lint [--json|--text] [--fail-on-warning]', 2);
        }

        try {
            $entities = is_dir($entityDir) ? $this->scanner->scanDir($entityDir) : [];
            if ($entities === []) {
                return $this->fail($json, 'No entities found in app/Entity.', self::FAILURE);
            }

            $generator = new MigrationGenerator($this->db);
            $current = $generator->getIntrospector()->introspect();
            $plan = $generator->computeDiff(array_map(static fn ($meta) => $meta->className, $entities), $current);
            $warnings = $this->linter->lint($plan, $current);
        } catch (Throwable) {
            return $this->fail($json, 'Unable to build the migration plan. Check entity metadata and the database connection.', self::FAILURE);
        }

        $status = $warnings === [] ? 'ok' : 'warnings';
        if ($json) {
            IntrospectionOutput::json([
                'status' => $status,
                'change_count' => $plan->changeCount(),
                'warnings' => array_map(static fn (MigrationWarning $warning) => get_object_vars($warning), $warnings),
            ]);
        } else {
            $this->line(sprintf('Migration plan: %d change(s), %d warning(s).', $plan->changeCount(), count($warnings)));
            foreach ($warnings as $warning) {
                $target = $warning->subject === null ? $warning->table : "{$warning->table}.{$warning->subject}";
                $target = preg_replace('/[\x00-\x1f\x7f]/', '?', $target) ?? '';
                $this->line("[$warning->code] $target: $warning->message $warning->recommendation");
            }
        }

        return $warnings !== [] && in_array('--fail-on-warning', $args, true) ? self::FAILURE : self::SUCCESS;
    }

    private function fail(bool $json, string $message, int $code): int
    {
        if ($json) {
            IntrospectionOutput::json(['status' => 'error', 'message' => $message]);
        } else {
            $this->error($message);
        }

        return $code;
    }
}
