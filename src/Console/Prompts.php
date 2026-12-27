<?php
declare(strict_types=1);

namespace MonkeysLegion\Cli\Console;

use Closure;
use InvalidArgumentException;

/** Line-oriented prompts with deterministic defaults when no terminal is available. */
final class Prompts
{
    /** @param Closure(string): (?string) $read Returns null at EOF. */
    public function __construct(private readonly bool $interactive, private readonly Closure $read) {}

    public static function terminal(bool $noInteraction = false): self
    {
        return new self(!$noInteraction && stream_isatty(STDIN) && stream_isatty(STDERR), static function (string $prompt): ?string {
            fwrite(STDERR, $prompt);
            $line = fgets(STDIN);
            return $line === false ? null : trim($line);
        });
    }

    public function text(string $question, string $default = ''): string
    {
        $answer = $this->read($question . ($default === '' ? '' : " [{$default}]") . ': ');
        return $answer === '' ? $default : $answer;
    }

    public function confirm(string $question, bool $default = false): bool
    {
        $answer = strtolower($this->read($question . ($default ? ' [Y/n] ' : ' [y/N] ')));
        return $answer === '' ? $default : in_array($answer, ['y', 'yes'], true);
    }

    /** @param non-empty-list<string> $choices */
    public function select(string $question, array $choices, int $default = 0): string
    {
        $this->validate($choices, [$default]);
        $reply = $this->read($this->menu($question, $choices) . "Choice [{$default}]: ");
        return $reply !== '' && ctype_digit($reply) && isset($choices[(int) $reply]) ? $choices[(int) $reply] : $choices[$default];
    }

    /** @param non-empty-list<string> $choices @param list<int> $defaults @return list<string> */
    public function multiselect(string $question, array $choices, array $defaults = []): array
    {
        $this->validate($choices, $defaults);
        $reply = $this->read($this->menu($question, $choices) . 'Choices (comma-separated) [' . implode(',', $defaults) . ']: ');
        $indices = $defaults;
        if ($reply !== '') {
            $indices = [];
            foreach (explode(',', $reply) as $part) {
                $part = trim($part);
                if (!ctype_digit($part) || !isset($choices[(int) $part])) {
                    $indices = $defaults;
                    break;
                }
                $indices[] = (int) $part;
            }
        }
        return array_values(array_map(static fn (int $index): string => $choices[$index], array_unique($indices)));
    }

    /** @param non-empty-list<string> $choices */
    public function search(string $question, array $choices, int $default = 0): string
    {
        $this->validate($choices, [$default]);
        $term = $this->read($question . ' (filter): ');
        if ($term === '') {
            return $choices[$default];
        }
        $matches = array_values(array_filter($choices, static fn (string $choice): bool => stripos($choice, $term) !== false));
        return match (count($matches)) {
            0 => $choices[$default],
            1 => $matches[0],
            default => $this->select($question, $matches),
        };
    }

    private function read(string $prompt): string
    {
        return $this->interactive ? trim(($this->read)($prompt) ?? '') : '';
    }

    private function menu(string $question, array $choices): string
    {
        if (!$this->interactive) {
            return '';
        }
        $lines = [$question];
        foreach ($choices as $i => $choice) {
            $lines[] = "  [{$i}] {$choice}";
        }
        return implode(PHP_EOL, $lines) . PHP_EOL;
    }

    private function validate(array $choices, array $defaults): void
    {
        if ($choices === [] || !array_is_list($choices)) {
            throw new InvalidArgumentException('Choices must be a non-empty list.');
        }
        foreach ($defaults as $index) {
            if (!is_int($index) || !isset($choices[$index])) {
                throw new InvalidArgumentException('A default choice is outside the list.');
            }
        }
    }
}
