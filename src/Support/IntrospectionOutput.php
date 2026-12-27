<?php

declare(strict_types=1);

namespace MonkeysLegion\Cli\Support;

/** Output conventions for commands that explicitly opt into read-only introspection. */
final class IntrospectionOutput
{
    /** @param list<string> $args Command arguments, excluding the script and command name. */
    public static function wantsJson(array $args): bool
    {
        return in_array('--json', $args, true)
            || (!in_array('--text', $args, true) && filter_var(getenv('ML_AGENT_MODE'), FILTER_VALIDATE_BOOLEAN));
    }

    /** @param array<string, mixed> $report */
    public static function json(array $report): void
    {
        echo json_encode(['schema_version' => 1, ...$report], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), PHP_EOL;
    }
}
