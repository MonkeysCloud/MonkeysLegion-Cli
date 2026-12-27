<?php
declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;

#[CommandAttr('make:agent', 'Generate an Apex agent factory')]
final class MakeAgentCommand extends Command
{
    use NewMakerFiles;

    protected function handle(): int
    {
        $name = $this->makerClassName($this->argument(0) ?? $this->ask('Agent name (e.g., Summarizer):'));
        $agent = $name === null ? null : $this->makerClassName($this->removeSuffix($name, 'Agent'));
        if ($agent === null) {
            return $this->fail('A valid Apex agent name is required.');
        }

        $agentName = str_replace('_', '-', $this->toSnakeCase($agent));
        $stub = <<<PHP
            <?php
            declare(strict_types=1);

            namespace App\\Agent;

            use MonkeysLegion\\Apex\\Agent\\Agent;
            use MonkeysLegion\\Apex\\AI;

            final class {$agent}Agent
            {
                // Supply a configured Apex AI instance; creating the agent does not call a provider.
                public function create(AI \$ai): Agent
                {
                    return new Agent(
                        name: '{$agentName}',
                        role: 'Summarize the supplied text concisely without adding new facts.',
                        ai: \$ai,
                    );
                }
            }

            PHP;

        return $this->writeNewMakerFiles(["app/Agent/{$agent}Agent.php" => $stub]);
    }
}
