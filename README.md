# MonkeysLegion CLI v2

> Attribute-driven, PHP 8.4+ command-line toolkit for the MonkeysLegion framework.

[![PHP Version](https://img.shields.io/badge/php-%3E%3D8.4-8892BF.svg)](https://php.net)
[![License](https://img.shields.io/badge/license-MIT-brightgreen.svg)](LICENSE)
[![Tests](https://img.shields.io/badge/tests-152%20passing-success)](phpunit.xml.dist)

---

## Table of Contents

- [Installation](#installation)
- [Quick Start](#quick-start)
- [Create a Project](#create-a-project)
- [Production Configuration Doctor](#production-configuration-doctor)
- [2.x Upgrade Check](#2x-upgrade-check)
- [Managed Agent Guidelines](#managed-agent-guidelines)
- [Architecture](#architecture)
- [Command Reference](#command-reference)
- [Entity Generator](#entity-generator)
- [Migration System](#migration-system)
- [Maker Commands](#maker-commands)
- [Writing Custom Commands](#writing-custom-commands)
- [Console Output API](#console-output-api)
- [Testing](#testing)
- [Contributing](#contributing)

---

## Installation

```bash
composer require monkeyscloud/monkeyslegion-cli:^2.0
```

**Requirements:** PHP 8.4+, `nikic/php-parser` (for entity AST manipulation).

---

## Quick Start

```bash
# List all commands
php ml list

# Filter by prefix
php ml make:

# Generate an entity interactively
php ml make:entity User

# Generate an entity non-interactively (CI mode)
php ml make:entity Product --fields="name:string,price:decimal:nullable,sku:string"

# Run migrations
php ml migrate
```

---

## Create a Project

Run `ml new` from the directory where you want the project. Use the CLI's Composer-installed binary (for example, on your `PATH` from a global Composer installation). You don't need an existing MonkeysLegion application, but `composer` must be on your `PATH`.

```bash
ml new                              # prompt for a directory and starter kit in a terminal
ml new my-api --kit=api
ml new my-live --kit=live
ml new my-inertia --kit=inertia --json
```

| Kit | Released Composer project |
| --- | --- |
| `api` (default) | `monkeyscloud/monkeyslegion-starter-api` |
| `live` | `monkeyscloud/monkeyslegion-starter-live` |
| `inertia` | `monkeyscloud/monkeyslegion-starter-inertia` |

The installer uses stable Composer releases and never overwrites an existing path. If Composer fails, any partial project is left in place for inspection. Use `--no-interaction` to suppress terminal prompts. `--json` also disables prompts and writes one JSON object (`ok`, `message`, `kit`, `directory`) to stdout, with Composer output on stderr. The exit status is `0` on success and `1` on failure.

---

## Production Configuration Doctor

Run the **package binary** from the project (not a global `ml` or a starter's `bin/ml` wrapper):

```bash
php vendor/bin/ml doctor --env=production --json
```

`--env=production` selects the checks. It does not set `APP_ENV` or make the loader select `.env.production`; export `APP_ENV=production` when that is how the deployment selects its dotenv file. Run with the same environment and source files as the deployment. Omit `--json` for a human-readable report.

The doctor checks the source configuration without booting the application, reading or writing compiled config, or connecting to services. It requires `APP_ENV` and `app.env` to resolve to production, debug to be off, a valid HTTPS app URL, and a base64 app key encoding 32 bytes. It checks for a configured JWT secret when JWT config is present and secure cookies when session config is present and enabled. Configured mail and queue sections without an active delivery driver produce warnings; these do not block deployments that intentionally omit those services. A pass does not attest secret strength, runtime/cache configuration, TLS, mail delivery, or queue workers.

`--json` writes one object with `schema_version`, `environment`, `status`, and `checks`. Each check has an `id`, `status` (`pass`, `fail`, or `warn`), and a fixed `message`. Configuration values and parser errors are not printed. Use check IDs and the process exit code in automation:

| Exit | Report status | Meaning |
| --- | --- | --- |
| `0` | `pass` | No blocking findings; warnings may be present. |
| `1` | `fail` | At least one production check failed. |
| `2` | `error` | Invalid invocation or source configuration could not be inspected. |

---

## 2.x Upgrade Check

Run the installed **package binary** from the application, not a global CLI or a starter's `bin/ml` wrapper:

```sh
php vendor/bin/ml upgrade:check
php vendor/bin/ml upgrade:check --json --fail-on-warning
php vendor/bin/ml upgrade:check --deprecations-log=storage/logs/deprecations.log
```

`upgrade:check` creates a checklist without booting the framework, running PHP config, accessing compiled caches, connecting to services, or changing files. It reads `config/app.mlc` and other top-level `.mlc` files (excluding `*.example.mlc`), with normal MLC includes and dotenv resolution. Use the environment you want to assess. The checklist covers a curated set of **supported compatibility paths**, not all config keys: the `config/database.php` fallback when no MLC connections are defined, shared `logging.path` / `logging.max_files` defaults for rotating files, and legacy `VerifyCsrfToken` IDs in `middleware.global` and `middleware.aliases`. These remain supported in 2.x; review the recommendation before changing them.

For runtime evidence, it checks the dedicated `var/logs/deprecations.log` file when present. If your application keeps that channel elsewhere, use `--deprecations-log=PROJECT_RELATIVE_PATH` to select one readable regular file inside the project (for example, a rotated log or local export of a remote channel). A nonblank record in that file is a reminder to review it locally. The published Framework `HttpBootstrap::run()` notice also produces a specific replacement recommendation, once per report. Other log records are not classified. The command does not configure a channel, scan general application logs or PHP code, or establish that logged entries are still active. Missing or empty logs do not prove that runtime deprecations are absent. Only use a file dedicated to deprecations.

Use `--json` for a single versioned report (`schema_version: 1`). It contains `status` (`ok`, `warnings`, or `error`), `deprecations_log` (`missing`, `empty`, `recorded`, `unreadable`, or `not_checked`), `findings` (each with a stable `id`, `message`, and `recommendation`), and `error` (a fixed diagnostic or `null`). No config values, raw log records, parser details, or selected paths are emitted. `ML_AGENT_MODE=1` defaults to JSON; `--text` overrides that default.

| Exit | Meaning |
| --- | --- |
| `0` | Assessment completed; findings are advisory by default. An absent default log is not an error. |
| `1` | The assessment found warnings and `--fail-on-warning` was set. |
| `2` | Invalid invocation, source MLC could not be inspected, or the log could not be read (including a missing explicitly selected file). |

A clean checklist is not an upgrade guarantee. Consult the release notes and test your application before deploying. This command does not apply configuration changes, run Rector, install packages, or modify dependencies.

---

## Read-only diagnostics and prompts

`ml about` includes an offline `framework_support` comparison against the CLI's shipped support baseline. It never queries Packagist, so check the linked policy and registry for successor releases and current support.

`ml about --json` reports installed versions, recognized source driver labels, local cache indicators, and a summary of the production doctor checks. `ml opcache:status --json` reports the current PHP process, not a separate FPM or worker process. Both work without booting the application. `ML_AGENT_MODE=1` defaults `about`, `doctor`, `opcache:status`, and `upgrade:check` to JSON; pass `--text` to override. This does not change write commands or every diagnostic command.

For custom commands, `MonkeysLegion\Cli\Console\Prompts::terminal($noInteraction)` offers `text`, `confirm`, `select`, `multiselect`, and `search`. Without a TTY or with explicit no-interaction, these return the supplied defaults without reading input. Use a negative default for confirmation of consequential actions. Existing table, progress, and spinner helpers remain available.

## Managed Agent Guidelines

From an installed MonkeysLegion application:

```sh
php vendor/bin/ml ai:install
php vendor/bin/ml ai:update
```

Both commands create or refresh the MonkeysLegion-managed block in `AGENTS.md` and `CLAUDE.md`. They preserve text outside the markers and list the actual installed MonkeysLegion package versions. Run `ai:update` after updating Composer dependencies. Repeating either command with unchanged inputs leaves the files untouched. Review and commit the generated diff as you would other project documentation.

### Agent skills pack

The same commands install standalone `SKILL.md` recipes under `.agents/skills/` and `.claude/skills/`:

- `monkeyslegion-live-component`: scaffold a Live component, render it, and verify a client/server round trip.
- `monkeyslegion-authenticated-api`: add a guarded JSON endpoint with a policy, input validation, and HTTP feature tests.
- `monkeyslegion-queued-outbox`: record work transactionally, relay to a durable queue, and test retries and duplicate delivery.

The recipes are installed even if their optional framework packages are absent; each recipe describes how to check prerequisites. The CLI only writes documentation, not application code or dependencies. It refreshes a previous managed copy only if its checksum still matches. Existing unmarked or edited skills are reported as preserved; unrelated files and directories are left alone. To take ownership, edit the skill and remove its generated checksum comment. To restore the bundled copy, back up or move your copy and rerun `ai:update`. Symlinks and paths of the wrong type in a skill destination cause the command to refuse the sync.

### Optional dev MCP registration

The commands run without booting the application or reading its environment configuration. When MCP 2 and the compatible PHP SDK are installed, they add a `monkeyslegion-dev` entry to `.mcp.json`. Existing entries, including an existing `monkeyslegion-dev`, are left intact. The commands do not make network requests.

To opt in from an application with Apex 1.1.3 or newer:

```sh
composer require --dev 'monkeyscloud/monkeyslegion-mcp:^2.0' 'mcp/sdk:~0.10.0' -W
php vendor/bin/ml ai:install
```

Start the registered command with the project as its working directory. `php vendor/bin/ml mcp:dev` requires the effective environment and `app.env` to be `local`, `dev`, or `development`. Use it only in a trusted checkout: route enumeration loads project controller classes but does not dispatch them. The stdio tools expose framework and PHP versions, attribute route names/methods/paths, and Markdown search results from the installed checkout (relative paths only). No HTTP listener, OAuth, arbitrary commands, database access, raw logs, or configuration values are exposed by the dev server.

## Architecture

### v2 Design Principles

1. **Attribute-driven** — Commands register via `#[Command('name', 'description')]` attributes
2. **PHP 8.4+** — Leverages asymmetric visibility (`public private(set)`), property hooks, `readonly` classes
3. **Zero boilerplate** — Entity properties are public (no getter/setter generation); only collection relations get add/remove/get helpers
4. **Dual mode** — Every generator supports both interactive wizard and `--flags` non-interactive usage
5. **PSR-4 split** — Each enum/class lives in its own file for proper autoloading

### Directory Structure

```
src/
├── CliKernel.php              # Attribute-driven kernel with auto-discovery
├── Command/                   # 39 built-in commands
│   ├── MakerHelpers.php       # Shared trait for make:* commands
│   ├── MakeEntityCommand.php  # Interactive entity wizard
│   ├── MigrateCommand.php     # Migration runner
│   └── ...
├── Config/                    # Configuration value objects
│   ├── EntityConfig.php       # Aggregate config for entity wizard
│   ├── FieldType.php          # Database field type enum (36 types)
│   ├── FieldTypeConfig.php    # Field type resolver
│   ├── PhpTypeMap.php         # DB type → PHP type mapping
│   ├── RelationKind.php       # Relation kind enum (4 kinds)
│   ├── RelationKeywordMap.php # Relation attribute names
│   └── RelationInverseMap.php # Inverse relation resolver
├── Console/                   # Console abstractions
│   ├── Attributes/Command.php # #[Command] attribute class
│   ├── Command.php            # Base command with 20+ helpers
│   ├── Output/
│   │   ├── TableRenderer.php  # UTF-8 box-drawing tables
│   │   ├── ProgressBar.php    # Progress bar with ETA
│   │   └── Spinner.php        # Braille animation spinner
│   └── Traits/Cli.php         # Colored output builder (CliLineBuilder)
├── Helpers/
│   └── Identifier.php         # PHP identifier validator
├── Service/
│   └── ClassManipulator.php   # PhpParser-based AST entity editor
└── Support/
    └── CommandFinder.php      # Auto-discovery via Composer PSR-4
```

---

## Command Reference

### General

| Command | Description |
|---------|-------------|
| `list` / `help` | Display all available commands |
| `new` | Create a project from a released starter kit |
| `about` | Framework, PHP, and environment information |
| `down` | Put application in maintenance mode |
| `up` | Bring application out of maintenance mode |
| `tinker` | Interactive REPL with DI container |
| `optimize` | Run config:cache + route:cache + clear old caches |

### Database (`db:`)

| Command | Description |
|---------|-------------|
| `db:create` | Create the database schema from .env credentials |
| `db:seed` | Run database seeders (optionally specify one) |
| `db:wipe` | Drop all tables in the database |

### Cache (`cache:` / `config:`)

| Command | Description |
|---------|-------------|
| `cache:clear` | Clear the compiled view cache |
| `config:cache` | Compile config files into a cached file |

### Environment (`env:`)

| Command | Description |
|---------|-------------|
| `env:sync` | Compare .env with .env.example for missing keys |
| `key:generate` | Generate a new APP_KEY in your .env file |

### Migration (`migrate:`)

| Command | Aliases | Description |
|---------|---------|-------------|
| `migrate` | `m` | Run pending database migrations |
| `migrate:rollback` | `m:rb` | Rollback the last migration batch |
| `migrate:fresh` | — | Drop all tables and re-run all migrations |
| `migrate:refresh` | — | Rollback all and re-run all migrations |
| `migrate:status` | `m:st` | Show ran and pending migrations |
| `make:migration` | — | Generate a blank migration file |
| `schema:update` | — | Compare entities → database and apply changes |
| `migrate:lint` | — | Review potential risks in the entity-to-database schema plan without applying it |

```bash
php ml migrate:lint
php ml migrate:lint --json --fail-on-warning
```

The command compares `app/Entity` to the configured database using schema metadata. It does not execute DDL, change data, or read pending migration files. Unmanaged tables are left out of the plan. Use a connection with read-only permissions when reviewing a shared database.

Warnings are advisory by default (exit `0`); `--fail-on-warning` makes findings exit `1`. A missing entity set or a plan that cannot be built also exits `1`, and invalid arguments exit `2`. JSON output includes `schema_version`, `status`, `change_count`, and `warnings` on a successful review. `ML_AGENT_MODE` selects JSON unless overridden by `--text`.

A clean report is not a safety guarantee: the linter sees only the metadata the database introspector provides. Review actual migration SQL, engine-specific locking and rollback separately.

### Maker (`make:`)

| Command | Description |
|---------|-------------|
| `make:entity` | Generate or update an Entity class with fields & relationships |
| `make:repository` | Generate a Query repository for an entity; use `--table=...` for custom mappings |
| `make:live` | Generate a Live component and view (requires Live to use the scaffold) |
| `make:mcp-tool` | Generate an MCP tool class; registration is explicit |
| `make:agent` | Generate an Apex agent factory; configure a provider before use |
| `make:controller` | Generate a new Controller class |
| `make:middleware` | Generate a PSR-15 middleware class |
| `make:service` | Generate a service class |
| `make:dto` | Generate a readonly DTO class |
| `make:enum` | Generate a backed enum class |
| `make:event` | Generate a domain event class |
| `make:listener` | Generate an event listener class |
| `make:job` | Generate a queue job class |
| `make:resource` | Generate a JSON:API resource class |
| `make:factory` | Generate an entity factory for testing |
| `make:observer` | Generate an entity lifecycle observer |
| `make:policy` | Generate an authorization policy class |
| `make:seeder` | Generate a database seeder class |
| `make:test` | Generate a PHPUnit test class |
| `make:command` | Generate a custom CLI command |

### Factory states and sequences

For factories that extend `MonkeysLegion\Cli\Factory\ModelFactory`, use a named state for shared defaults and `sequence()` to cycle through attribute maps in a batch:

```php
$accounts = (new AccountFactory())
    ->state('trial', ['plan' => 'trial'])->apply('trial')
    ->sequence(['region' => 'eu'], ['region' => 'us'])
    ->count(3)
    ->make(); // Regions: eu, us, eu.
```

For each entity, the factory applies its definition, active states, sequences in registration order, then the overrides passed to `make()` or `create()`. An empty map leaves that row's current attributes unchanged. Each batch starts at the first map; `new()` starts a fresh factory without configured sequences. `make()` does not persist, and `create()` persists only if the subclass implements `persist()`.

The existing `make:factory` command still generates a standalone factory. To use named states and sequences, extend `ModelFactory` and supply the entity class and default `definition()` instead.

### Routing (`route:`)

| Command | Description |
|---------|-------------|
| `route:list` | List all registered routes (filter with `--method`, `--path`) |
| `route:cache` | Cache all routes for production |

### API

| Command | Description |
|---------|-------------|
| `openapi:export` | Dump OpenAPI spec to stdout or a file |

---

## Entity Generator

### Interactive Mode

```bash
php ml make:entity User
```

Launches a wizard that lets you:
1. **Add fields** — Choose from 36 database types with nullable support
2. **Add relationships** — OneToOne, OneToMany, ManyToOne, ManyToMany with automatic inverse generation
3. **Save** — Writes the entity using PhpParser AST manipulation (non-destructive)

### Non-Interactive Mode

```bash
php ml make:entity Product --fields="name:string,price:decimal:nullable,sku:string,active:boolean"
```

Parses `field:type[:nullable]` triplets and applies them in a single pass. Ideal for CI pipelines.

### Generated Entity (v2 Style)

```php
<?php
declare(strict_types=1);

namespace App\Entity;

use MonkeysLegion\Entity\Attributes\Entity;
use MonkeysLegion\Entity\Attributes\Field;
use MonkeysLegion\Entity\Attributes\Id;

#[Entity]
class Product
{
    #[Id]
    #[Field(type: 'unsignedBigInt', autoIncrement: true)]
    public private(set) int $id;

    #[Field(type: 'string')]
    public string $name;

    #[Field(type: 'decimal', nullable: true)]
    public ?float $price = null;

    #[Field(type: 'string')]
    public string $sku;

    #[Field(type: 'boolean')]
    public bool $active;
}
```

**Key v2 differences from v1:**
- `#[Id]` + `#[Field]` dual attributes (instead of combined)
- `public private(set)` for the primary key (PHP 8.4 asymmetric visibility)
- No getter/setter methods — public properties are the API
- Collection relations still get `add{Entity}()`, `remove{Entity}()`, `get{Prop}()` helpers

---

## Migration System

Built on top of `monkeyscloud/monkeyslegion-migration` v1.x:

```bash
# Generate a blank migration
php ml make:migration CreateUsersTable

# Run pending migrations
php ml migrate

# Check status
php ml migrate:status

# Rollback last batch
php ml migrate:rollback

# Fresh start (drop all + re-run)
php ml migrate:fresh

# Refresh (rollback all + re-run)
php ml migrate:refresh

# Auto-generate from entities
php ml schema:update
php ml schema:update --force   # Apply without confirmation
```

---

## Maker Commands

All maker commands follow a consistent pattern:

```bash
# With argument
php ml make:service UserService

# Interactive (no argument)
php ml make:service
# → prompts for name

# Force overwrite
php ml make:service UserService --force
```

Generated stubs use v2 conventions:
- `declare(strict_types=1)`
- `final class` by default
- PSR-4 namespace matching directory structure
- Typed properties and constructor promotion

---

## Writing Custom Commands

### 1. Create the Command

```php
<?php
declare(strict_types=1);

namespace App\Command;

use MonkeysLegion\Cli\Console\Attributes\Command as CommandAttr;
use MonkeysLegion\Cli\Console\Command;

#[CommandAttr('app:sync', 'Sync data from external API', aliases: ['sync'])]
final class SyncCommand extends Command
{
    public function __construct(
        private readonly ApiClient $client,
    ) {
        parent::__construct();
    }

    protected function handle(): int
    {
        $count = $this->option('limit', 100);
        $force = $this->hasOption('force');

        $this->info("Syncing {$count} records...");

        $result = $this->spinner('Fetching data...', function () use ($count) {
            return $this->client->fetch((int) $count);
        });

        $this->table(
            ['ID', 'Name', 'Status'],
            array_map(fn($r) => [$r->id, $r->name, $r->status], $result),
        );

        $this->info("✅ Synced " . count($result) . " records.");

        return self::SUCCESS;
    }
}
```

### 2. Auto-Discovery

Commands in `app/Command/` or `app/Cli/Command/` are auto-discovered. No registration needed.

### 3. Available Helpers

```php
// Output
$this->info('Green message');
$this->warn('Yellow warning');
$this->error('Red error → STDERR');
$this->comment('Gray italic');
$this->alert('Boxed alert');
$this->line('Plain text');
$this->newLine(2);

// Colored output builder
$this->cliLine()
    ->add('Status: ', 'cyan', 'bold')
    ->add('OK', 'green')
    ->print();

// Interactive prompts
$name    = $this->ask('Name:');
$confirm = $this->confirm('Continue?', true);
$choice  = $this->choice('Option:', ['A', 'B', 'C'], 0);
$pass    = $this->secret('Password:');
$val     = $this->anticipate('Search:', $suggestions, 'default');

// Progress
$this->progressStart(100, 'Processing');
for ($i = 0; $i < 100; $i++) {
    $this->progressAdvance();
}
$this->progressFinish();

// Spinner
$result = $this->spinner('Computing...', fn() => heavyTask());

// Table
$this->table(['Name', 'Age'], [['Alice', '30'], ['Bob', '25']]);

// Arguments & options
$arg    = $this->argument(0);           // positional
$opt    = $this->option('name', 'def'); // --name=value
$flag   = $this->hasOption('verbose');  // --verbose
$all    = $this->allOptions();          // all --options
```

---

## Console Output API

### CliLineBuilder

Build multi-colored, multi-styled output lines:

```php
$this->cliLine()
    ->add('Error: ', 'red', 'bold')
    ->add('File not found ', 'white')
    ->add('/path/to/file', 'yellow', 'underline')
    ->print();

// Semantic shortcuts
$this->cliLine()
    ->success('✓ ')
    ->info('Processing ')
    ->muted('(3 items)')
    ->print();
```

**Colors:** `black`, `red`, `green`, `yellow`, `blue`, `magenta`, `cyan`, `white`, `gray`, `bright_*`
**Styles:** `bold`, `dim`, `italic`, `underline`, `blink`, `reverse`, `hidden`, `strikethrough`

### TableRenderer

UTF-8 box-drawing tables with column alignment:

```php
$this->table(
    ['Name', 'Type', 'Nullable'],
    [
        ['id', 'unsignedBigInt', 'No'],
        ['email', 'string', 'No'],
        ['bio', 'text', 'Yes'],
    ],
    ['l', 'l', 'c'],  // left, left, center alignment
);
```

### ProgressBar & Spinner

```php
// Progress bar with ETA
$this->progressStart(1000, 'Migrating');
// → [████████████░░░░░░░░░░░░░░░░░░] 40% 400/1000 ETA 0:02

// Spinner for indeterminate operations
$result = $this->spinner('Analyzing schema...', fn() => $scanner->scan());
// → ⠙ Analyzing schema...
// → ✓ Analyzing schema
```

---

## Testing

```bash
# Run all tests
vendor/bin/phpunit

# With coverage (requires pcov/xdebug)
vendor/bin/phpunit --coverage-text

# Specific test suite
vendor/bin/phpunit tests/Unit/Service/ClassManipulatorTest.php
```

**Current stats:** 152 tests, 299 assertions across 12 test files.

### Test Coverage

| Component | Tests | Focus |
|-----------|-------|-------|
| `ClassManipulatorTest` | 18 | AST manipulation, field/relation generation |
| `CommandTest` | 30 | argument(), option(), hasOption(), output, safeQuery |
| `EntityConfigTest` | 12 | PhpTypeMap, RelationKeywordMap, RelationInverseMap |
| `FieldTypeConfigTest` | 7 | Field type parsing and validation |
| `CliLineBuilderTest` | 15 | Multi-colored output building |
| `CommandAttributeTest` | 8 | #[Command] attribute properties |
| `ProgressBarTest` | 7 | Progress rendering |
| `TableRendererTest` | 20 | Table formatting and alignment |
| `SpinnerTest` | 8 | Spinner animation |
| `MakerHelpersTest` | 10 | toPascalCase, ensureSuffix, etc. |
| `IdentifierTest` | 9 | PHP identifier validation |
| Additional | 8 | Edge cases and integration |

---

## Contributing

1. Fork and create a feature branch from `2.x-dev`
2. Follow MonkeysLegion v2 coding standards (PSR-12 + `declare(strict_types=1)`)
3. Write tests for new functionality
4. Run `vendor/bin/phpunit` and ensure all tests pass
5. Submit a PR against `2.x-dev`

---

## License

MIT © 2026 MonkeysCloud Team
