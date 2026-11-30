# Fluxx

Symfony bundle that runs an application's synchronization workflows between systems: steps declared in PHP, executed asynchronously through Messenger on Redis, every run recorded with its payloads, locks, retries and reports, and an operator back office to follow, relaunch and cancel them. Part of the [Switchyard](https://github.com/sevj/switchyard) suite.

This file guides an agent that develops Fluxx itself. To use Fluxx in an application, read `README.md`.

Design: Fluxx has no design document of its own in the switchyard repository (`../switchyard`). Read `docs/design/suite.md` there for the suite's conventions, extension points and roles, `docs/storage.md` for storage and `docs/design/fluxx-ui-inventory.md` for the screens; in this repository, `docs/design/loops-and-polling.md` for loops and polling steps, and `TODO.md` for the backlog. Read the relevant section before starting a feature.

## Workflow

- Default branch: `master`. One feature or fix per branch, cut from it: `feature/<name>`, `fix/<name>`. Never commit on the default branch.
- A branch is merged with `git merge --no-ff` once the feature is complete and `composer qa` is green.
- Merging into the default branch, pushing it, tagging and releasing are asked to the user first. Feature branches can be pushed.
- Git over SSH only (`git@github.com:sevj/fluxx.git`).
- `CHANGELOG.md` follows Keep a Changelog 1.1.0. The branch fills `[Unreleased]` as it goes, with *Upgrade notes* whenever the host application has something to do; entries are written for the host developer, in full sentences. The release commit turns `[Unreleased]` into the version with its date, then the version is tagged `vX.Y.Z`.
- Commit messages in English, imperative mood, one concern per commit.
- A change another Switchyard package needs (switchyard-kit, switchyard-ui, switchyard-contracts, another product) goes on a branch of that package, never on its default branch.

## Running things

PHP is not installed on the host: everything runs in Docker. `vendor/` and the caches (test kernel, PHPStan, php-cs-fixer) live in Docker volumes, never on the Windows bind mount: it is slow, and it makes Symfony's glob discovery skip classes in kernel tests (false "Cannot autowire" failures). Containers are capped at 2 CPUs.

The repository has no `compose.yaml`. Build the PHP image once (Fluxx needs `intl`, `redis`, `pdo_pgsql`, and `pdo_sqlite` for the tests):

```
docker build -t fluxx-php84 - <<'EOF'
FROM php:8.4-cli-alpine
RUN apk add --no-cache git unzip icu-dev libpq-dev linux-headers $PHPIZE_DEPS \
    && docker-php-ext-install intl pdo_pgsql \
    && pecl install redis && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS linux-headers
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_HOME=/tmp/composer
EOF
```

Then copy the sources into a volume and run the QA there, never on a bind mount of the clone:

```
docker run --rm --cpus 2 -v "$PWD:/src:ro" -v fluxx_src:/app -v fluxx_vendor:/app/vendor \
  -v composer-cache:/tmp/composer -w /app fluxx-php84 sh -c \
  'find /app -mindepth 1 -maxdepth 1 ! -name vendor -exec rm -rf {} + ; cp -a /src/. /app/ && rm -rf /app/.git && composer install -q && composer qa'
```

The repository has no `.gitattributes` yet: a Windows clone with `core.autocrlf=true` has CRLF line endings, and php-cs-fixer then reports every file. Clone with `git -c core.autocrlf=input clone …` (or set it in the clone before checking out).

`composer qa` runs php-cs-fixer (dry run), PHPStan, deptrac and PHPUnit; `composer test` and `composer cs-fix` exist too (`cs-fix` changes the copy in the volume: apply the diff it prints to the clone).

The tests need neither Redis nor a database server: the Messenger transport is `in-memory://`, and the database tests (`tests/Integration/*DatabaseTest.php` and a few others) run on SQLite. Set `FLUXX_TEST_DATABASE_URL` to run them on PostgreSQL or MySQL instead; their Fluxx tables are dropped and created again, so point it at a throwaway database, for instance a temporary `postgres:17-alpine` container on a Docker network of its own:

```
docker run ... -e FLUXX_TEST_DATABASE_URL='postgresql://test:test@pg:5432/fluxx?serverVersion=17' ... composer test
```

- Read the exit code of the command itself (`composer qa; echo $?`), never through a pipe.
- To see a page, drive headless Edge over CDP as `../tollbooth/scripts/browse.ts` does, on this repository's own port (9474). Never open a visible browser window.

## Architecture

- `Fluxx\FluxxBundle`, with its extension in `DependencyInjection\FluxxExtension` (configuration under `fluxx:`, tree in `DependencyInjection\Configuration`). Services in `config/services.yaml`, routes in `config/routes.yaml`, templates in `templates/`, translations in `translations/`, assets in `src/Resources/public`.
- Modules under `src/`, one namespace each; `deptrac.yaml` lists which module may use which:

  | Module | Role |
  | --- | --- |
  | `Workflow` | The engine: `WorkflowInterface` and `WorkflowDefinition` (the host's workflows, tagged `fluxx.workflow`), step contracts (`Step\*`), `FluxxEngine` and `SynchronousFluxxEngine`, the step message and its handler, payloads, locks (`Lock\WorkflowExecutionLockManager`), retries (`Retry\WorkflowRetryPolicy`), loops, polling, relaunch, cancellation, run reports |
  | `StepType` | The step type registry (`StepTypeRegistry`, `StepTypeProviderInterface`) |
  | `Entity`, `Repository` | Doctrine entities (runs, step runs, loop runs, payloads, locks, reports, worker states, settings, users) and the repositories, which expose query intent behind `*LookupInterface`s |
  | `Persistence` | `FluxxSchema` (the tables for `switchyard:setup` and `fluxx:setup`), `FluxxTables` (table names with the prefix), `TablePrefixListener` |
  | `Runtime` | What runs the workers: the Fluxx transports (`FluxxTransports`, the Redis connection factory), worker states and heartbeats, the runtime snapshot, rate limiters |
  | `Operations` | Operator and repair actions: retry, cancel, run listing, stale lock release, lost step redispatch, pending message reclaim, dead consumer purge, orphan run finishing |
  | `Reporting` | The daily recap (built, then mailed) and step statistics |
  | `Observer` | Pushing run reports and health snapshots to a Fluxx Observer instance |
  | `Settings` | Settings edited on the screens (runtime, daily recap), stored in `fluxx_setting` |
  | `Switchyard` | Everything the suite sees: product, navigation, health, summary, activity, search, alert types and signals, recurring tasks and schedulable targets for Headway, links and causes, Tollbooth inbound |
  | `Ui` | View models the controllers hand to the templates |
  | `Controller`, `Twig`, `Http` | Screens and polling endpoints, Twig extensions, redirect targets |
  | `User` | Access voter (`FluxxAccessVoter`) and the migration of 1.x users to the suite's |
  | `Command`, `Mapper` | Console commands (`fluxx:*`), the record mapper contract |
- Decisions that shape the code:
  - Steps run as Messenger messages (`RunWorkflowStepMessage`) on the `fluxx` transport, which must be Redis: the runtime screens and the repair operations read its streams and consumer groups. An optional continuation transport (`continuation_transport_name`, DSN in `MESSENGER_TRANSPORT_FLUXX_CONTINUE_DSN`) carries what follows the start of a run, so runs already started finish before new ones begin.
  - A step is retried only by `WorkflowRetryPolicy`, capped by `fluxx.runtime.defaults.max_global_retries`; the transport's `retry_strategy` never replays a step recorded as failed, only a relaunch does.
  - A workflow run takes a lock (`WorkflowExecutionLockConfiguration`: per workflow, per source/target or per business partition); a lock is recovered only from a run inactive for the stale timeout.
  - Persistence is Doctrine ORM, on the entity manager named by `fluxx.entity_manager` (the default one otherwise).
  - A step handler implements `Step\ExecutableWorkflowStepInterface` (or one of the typed `Step\*` interfaces): `execute(WorkflowContext, WorkflowStepInput): WorkflowStepResult`.

## Storage

Tables follow the suite's conventions (`docs/storage.md` in switchyard): dates in switchyard-kit's `utc_datetime_immutable` (written and read in UTC), structured data in `json`, flags in `boolean`, foreign keys inside the product only. Fluxx's columns are the suite's reference. The tables come from the entities and are declared in `Persistence\FluxxSchema` for `switchyard:setup` and `fluxx:setup`; a change that converts existing rows is an `UpgradeStep` there, named after the version (unique within the product). Hand-written SQL takes table names from `Persistence\FluxxTables` (the `fluxx.table_prefix`), never literals. A date bound in a query takes the `utc_datetime_immutable` type, or is formatted from a UTC `DateTimeImmutable`.

- Entities hold domain state and keep it consistent; repositories expose query intent, not generic data access, and keep query builders inside.
- `migrations/*.sql` are the reference schema and the upgrade scripts of 1.x versions, for hosts that apply SQL by hand.

## Suite conventions

- Everything Fluxx puts in the host is prefixed `fluxx`: services, parameters, routes (`fluxx_*`), tables (`fluxx_*`), transports, cache pools, commands (`fluxx:*`), translation domain `fluxx`.
- Back office under `/switchyard/fluxx/...`, pages extending switchyard-kit's `@SwitchyardKit/shell.html.twig`, drawn only with switchyard-ui components (`sy-*` classes, `sy_*` helpers, `--sy-*` tokens). Check `../switchyard/docs/design/ui-catalog.html` and `suite-pages.html` before drawing a screen.
- States map to tones (ok, running, waiting, warning, bad, neutral, info, off), never to colours.
- A product named on a screen shows its mark (`sy_product()`). Confirmations use `sy-dialog`, never the browser's `alert()` or `confirm()`.
- Roles: `ROLE_FLUXX_VIEWER`, `ROLE_FLUXX_OPERATOR`, plus `ROLE_SWITCHYARD_ADMIN`. `ROLE_FLUXX_USER` and `ROLE_ADMIN` still grant access for hosts coming from 1.x.
- Shortcuts shown: `Ctrl K` (suite search), `/` (page filter). Never `⌘`.
- Every visible string goes through translations, in English and French, with stable keys grouped by screen (`fluxx.runs.title`). Never build a key dynamically when a fixed structure is possible.
- Templates only present: the data is shaped in PHP (`Ui` view models) before rendering, and repeated markup goes into partials.
- A product never depends on another product: what two products share goes through switchyard-contracts, what appears in the back office through switchyard-kit. Heavy optional dependencies stay in `suggest`, and their adapters are registered only when the library is installed.

## Public API and versioning

Semantic Versioning. The public API is listed in the README's *Versioning* section; everything else is `@internal` and may change in any release.

- Removing or renaming a public class, attribute, interface method, configuration key, command or option is major.
- Adding a method to an interface hosts implement is major, unless it comes with a default.
- New classes, attributes, optional configuration keys, commands and options are minor. Fixes and refactors that keep the public API are patches.
- While the version is `0.x`, a minor may break; its changelog then says so under *Upgrade notes*.

## Code style

- PHP 8.4. `declare(strict_types=1)`, constructor promotion, enums, `final` classes, `readonly` wherever possible.
- Everything in English: code, configuration keys, translation keys, commits.
- Comments say why, never what. PHPDoc only for what PHP types cannot express: generics, array shapes, `@internal`.
- php-cs-fixer with the `@Symfony` rule set, PHPStan at level max (with `phpstan-baseline.neon`), deptrac for the module boundaries.
- Listeners, controllers and handlers stay thin. Logic lives in small services named after their intent, with constructor injection.

## Tests

- Unit tests for code that carries logic. No tests for getters or trivial wiring.
- Functional tests through a test kernel for the wiring, the HTTP contract and the screens.
- Layout: one folder per module under `tests/` (`tests/Workflow`, `tests/Operations`…), database and bundle tests in `tests/Integration`, shared fixtures in `tests/Fixture`. `tests/bootstrap.php` registers the `utc_datetime_immutable` type for tests that build their entity manager themselves.
