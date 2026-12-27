<?php
declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;

#[CommandAttr('make:mcp-tool', 'Generate an attribute-based MCP tool')]
final class MakeMcpToolCommand extends Command
{
    use NewMakerFiles;

    protected function handle(): int
    {
        $name = $this->makerClassName($this->argument(0) ?? $this->ask('Tool name (e.g., FormatText):'));
        $tool = $name === null ? null : $this->makerClassName($this->removeSuffix($name, 'Tool'));
        if ($tool === null) {
            return $this->fail('A valid MCP tool name is required.');
        }

        $toolName = $this->toSnakeCase($tool);
        $stub = <<<PHP
            <?php
            declare(strict_types=1);

            namespace App\\Mcp;

            use MonkeysLegion\\Mcp\\Attributes\\McpParam;
            use MonkeysLegion\\Mcp\\Attributes\\McpTool;

            final class {$tool}Tool
            {
                // Replace the sample transformation and describe the real tool before registering it.
                #[McpTool(name: '{$toolName}', description: 'Example: trim whitespace from text.')]
                public function run(#[McpParam(description: 'Text to trim.')] string \$text): string
                {
                    return trim(\$text);
                }
            }

            PHP;

        return $this->writeNewMakerFiles(["app/Mcp/{$tool}Tool.php" => $stub]);
    }
}
