<?php
declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use MonkeysLegion\Cli\Helpers\Identifier;

/** Validation and exclusive writes for generators that never overwrite files. */
trait NewMakerFiles
{
    use MakerHelpers;

    private function makerClassName(string $input): ?string
    {
        $name = $this->toPascalCase(trim($input, ' '));

        // Identifier also serves property names; class names have extra restrictions.
        return preg_match('/\A[A-Z][A-Za-z0-9]*\z/', $name) === 1
            && Identifier::isValid($name)
            && !in_array(strtolower($name), [
                'bool', 'false', 'float', 'int', 'iterable', 'mixed', 'never', 'null',
                'object', 'parent', 'resource', 'self', 'string', 'true', 'void',
            ], true)
            ? $name
            : null;
    }

    /** @param array<string, string> $files Project-relative path => file content */
    private function writeNewMakerFiles(array $files): int
    {
        $paths = [];
        foreach ($files as $relative => $content) {
            $path = function_exists('base_path') ? base_path($relative) : $relative;
            if (file_exists($path) || is_link($path)) {
                return $this->fail("File already exists: {$relative}");
            }
            $paths[$relative] = $path;
        }

        $created = [];
        foreach ($paths as $relative => $path) {
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0o755, true) && !is_dir($dir)) {
                $this->removeNewMakerFiles($created);
                return $this->fail("Cannot create directory for: {$relative}");
            }

            // Exclusive creation also protects a file created after the preflight.
            $stream = @fopen($path, 'xb');
            if ($stream === false) {
                $this->removeNewMakerFiles($created);
                return $this->fail("Cannot create new file: {$relative}");
            }

            $created[] = $path;
            $bytes = @fwrite($stream, $files[$relative]);
            $closed = @fclose($stream);
            if ($bytes !== strlen($files[$relative]) || !$closed) {
                $this->removeNewMakerFiles($created);
                return $this->fail("Cannot write file: {$relative}");
            }
        }

        foreach (array_keys($paths) as $relative) {
            $this->info("Created: {$relative}");
        }

        return self::SUCCESS;
    }

    /** @param list<string> $paths */
    private function removeNewMakerFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (!@unlink($path)) {
                $this->warn("Could not remove incomplete scaffold: {$path}");
            }
        }
    }
}
