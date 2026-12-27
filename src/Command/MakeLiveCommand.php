<?php
declare(strict_types=1);

namespace MonkeysLegion\Cli\Command;

use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;

#[CommandAttr('make:live', 'Generate a Live component and its view')]
final class MakeLiveCommand extends Command
{
    use NewMakerFiles;

    protected function handle(): int
    {
        $input = $this->argument(0) ?? $this->ask('Component name (e.g., Counter or Dashboard/Stats):');
        $parts = [];
        foreach (explode('/', $input) as $part) {
            $name = $this->makerClassName($part);
            if ($name === null) {
                return $this->fail('Use a valid component class name or slash-separated class names.');
            }
            $parts[] = $name;
        }

        $class = $parts[array_key_last($parts)];
        $namespace = implode('\\', ['App', 'Live', ...array_slice($parts, 0, -1)]);
        $viewParts = array_map(fn(string $part): string => str_replace('_', '-', $this->toSnakeCase($part)), $parts);
        $view = 'live.' . implode('.', $viewParts);
        $stub = <<<PHP
            <?php
            declare(strict_types=1);

            namespace {$namespace};

            final class {$class} extends \\MonkeysLegion\\Live\\LiveComponent
            {
                #[\\MonkeysLegion\\Live\\Attributes\\State(readonly: true)]
                public int \$count = 0;

                #[\\MonkeysLegion\\Live\\Attributes\\Action]
                public function increment(): void
                {
                    ++\$this->count;
                }

                public function render(): string
                {
                    return \$this->view('{$view}');
                }
            }

            PHP;
        $template = <<<'HTML'
            <div>
                <p>Count: {{ $count }}</p>
                <button type="button" ml:click="increment()">Increment</button>
            </div>

            HTML;

        return $this->writeNewMakerFiles([
            'app/Live/' . implode('/', $parts) . '.php' => $stub,
            'resources/views/live/' . implode('/', $viewParts) . '.ml.php' => $template,
        ]);
    }
}
