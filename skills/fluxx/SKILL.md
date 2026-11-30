---
name: fluxx
description: Build and run data synchronization workflows with Fluxx (sevj/fluxx), the Switchyard suite's Symfony bundle for multi-step jobs between systems - read from one system, transform, write to another, with retries, relaunches, loops over pages or batches, polling until something is ready, quotas and a run history with an operator UI. Use this skill whenever the user wants to move or sync data between systems, import or export records on a schedule, write or change a Fluxx workflow or one of its steps, paginate through an API in batches, wait for an export or a job to finish, retry or relaunch a failed run, understand why a run failed or is stuck, or set up the Fluxx workers, Redis transport and tables - even when they do not say "Fluxx", as long as the project has sevj/fluxx in its composer.json or asks for this kind of synchronization in a Symfony application.
---

# Fluxx

Fluxx runs **workflows**: a graph of **steps** declared in PHP. Each step is a small handler that receives the records of the steps it depends on and returns records for the next ones. Every step runs as a Symfony Messenger message on a worker, its input and output are stored, and every run is recorded, so an operator can see what happened, relaunch a run from any step, and see why it failed. Fluxx keeps those runs in the database (Doctrine ORM) and needs Redis for its queue.

Read this file first. It is enough for a correct workflow and a working installation. The references hold the detail:

| Read | When |
| --- | --- |
| `references/workflows.md` | Any step beyond read → write: joins, branches, reading an ancestor, idempotence, loops, polling, quotas, check steps, run reports, parameters, starting a run from code, calling a partner through Signalbox, reading what Tollbooth received |
| `references/operations.md` | Workers and Redis, retries and error categories, locks, statuses, relaunching or resuming runs, pruning, maintenance tasks, troubleshooting a stuck or failed run |
| `references/configuration.md` | Every `fluxx:` key, environment variables, the Messenger, Doctrine, route and security wiring |
| `references/extending.md` | Custom step types, report sections, live progress, declaring links, alerts and scheduling through the other Switchyard products |

Installing several Switchyard products, the shared back office, users, firewall and roles, and wiring Fluxx with Tollbooth, Signalbox, Headway or Flagman are covered by the `switchyard` skill. Use it for those parts.

## Before writing a workflow, check the installation

Look at the application first: `composer.json` (is `sevj/fluxx` there?), the bundles, `config/packages/messenger.yaml`, `.env`. A workflow that is never picked up, or steps that run inside the web request, usually come from one of these points. Each one is easy to miss, because nothing fails at boot:

1. **Redis and `ext-redis`.** Fluxx's transport is a Redis stream; `ext-redis` is a hard requirement of the package.
2. **The `fluxx` transport and `MESSENGER_TRANSPORT_FLUXX_DSN`.** Fluxx reads this environment variable itself (runtime page, self-heal), so define it even if you name the transport differently, and declare the transport with it:

   ```yaml
   # config/packages/messenger.yaml
   framework:
       messenger:
           transports:
               fluxx: '%env(MESSENGER_TRANSPORT_FLUXX_DSN)%'
           routing:
               Fluxx\Workflow\Message\RunWorkflowStepMessage: fluxx
               Fluxx\Workflow\Message\BuildRunReportMessage: fluxx
   ```

   ```dotenv
   # redis://host:port/<stream>/<group>/<consumer>: one consumer name per worker
   MESSENGER_TRANSPORT_FLUXX_DSN=redis://localhost:6379/fluxx/fluxx/worker1
   ```

   Without the routing, Messenger handles the messages synchronously: the whole run executes inside the request or command that started it.
3. **Workflows are tagged `fluxx.workflow`.** The bundle does not autoconfigure the application's classes. Add this to `config/services.yaml`, or tag each workflow service:

   ```yaml
   services:
       _instanceof:
           Fluxx\Workflow\WorkflowInterface:
               tags: ['fluxx.workflow']
   ```
4. **Routes.** Import them by path: the bundle class lives in `src/`, so `@FluxxBundle/config/routes.yaml` does not resolve.

   ```yaml
   # config/routes/fluxx.yaml
   fluxx:
       resource: '../../vendor/sevj/fluxx/config/routes.yaml'
   ```

   The screens are under `/switchyard/fluxx` and must sit behind the application's firewall (see the `switchyard` skill).

   Check `config/routes.yaml` too. A Symfony 7.3+ skeleton imports `resource: routing.controllers`, which loads the `#[Route]` controllers of every service, Fluxx's included, without the prefix Fluxx's routes file gives them: they then answer at `/`, `/workflows`… and `/switchyard/fluxx` is a 404. Import the application's own controllers by directory instead:

   ```yaml
   # config/routes.yaml
   controllers:
       resource: ../src/Controller/
       type: attribute
   ```

   `bin/console debug:router fluxx_home` must show `/switchyard/fluxx`.
5. **Tables.** `bin/console switchyard:setup` (every installed Switchyard product) or `bin/console fluxx:setup`; `--dump-sql` gives the SQL for a migration. Fluxx needs the Doctrine ORM; it maps its own entities.
6. **A worker.** `bin/console messenger:consume fluxx`. Nothing moves without one, apart from `--sync` runs.

## Write a workflow

A workflow is a service implementing `Fluxx\Workflow\WorkflowInterface`; its `definition()` returns the graph. A step handler implements `Fluxx\Workflow\Step\ExecutableWorkflowStepInterface`. Write one class per step: they are ordinary services, with their dependencies injected.

```php
<?php

namespace App\Workflow\Contacts;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Retry\WorkflowRetryBackoffStrategy;
use Fluxx\Workflow\Retry\WorkflowRetryPolicy;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition;

final readonly class ContactsSyncWorkflow implements WorkflowInterface
{
    public function __construct(
        private ReadContactsStep $read,
        private WriteContactsStep $write,
    ) {
    }

    public function definition(): WorkflowDefinition
    {
        return new WorkflowDefinition(
            code: 'contacts_sync',
            name: 'Contacts sync',
            sourceSystem: 'Shop',
            targetSystem: 'CRM',
            steps: [
                new WorkflowStepDefinition('read', 'Read the contacts', WorkflowStepType::Read, $this->read),
                new WorkflowStepDefinition('write', 'Write them to the CRM', WorkflowStepType::Write, $this->write, dependsOn: ['read']),
            ],
            retryPolicy: new WorkflowRetryPolicy(maxRetries: 3, delaySeconds: 60, backoffStrategy: WorkflowRetryBackoffStrategy::Exponential),
            description: 'Copies the shop customers changed since the last run to the CRM.',
        );
    }
}
```

```php
<?php

namespace App\Workflow\Contacts;

use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Report\StepReport;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ReadStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;

final readonly class ReadContactsStep implements ReadStepInterface
{
    public function __construct(private CustomerRepository $customers)
    {
    }

    public static function staticCode(): string
    {
        return 'read_contacts';
    }

    public function code(): string
    {
        return self::staticCode();
    }

    public function name(): string
    {
        return 'Read the contacts';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        $records = [];
        foreach ($this->customers->changedSinceLastSync() as $customer) {
            $records[] = ['id' => $customer->id(), 'email' => $customer->email(), 'name' => $customer->name()];
        }

        return new WorkflowStepResult(
            records: $records,
            processedCount: \count($records),
            report: StepReport::objects('Contacts')->read(\count($records)),
        );
    }
}
```

```php
// WriteContactsStep::execute(): the records of the steps it depends on arrive in $input.
public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
{
    $records = $input->mergedRecords();   // or $input->recordsFrom('read') for one upstream step
    $rejected = [];
    foreach ($records as $record) {
        try {
            $this->crm->upsertContact($record['email'], $record['name']);   // an upsert: safe to replay
        } catch (CrmRejectedContact $e) {
            $rejected[] = ['key' => (string) $record['id'], 'message' => $e->getMessage()];
        }
    }

    return new WorkflowStepResult(
        processedCount: \count($records),
        successCount: \count($records) - \count($rejected),
        errorCount: \count($rejected),
        report: StepReport::objects('CRM contacts')->updated(\count($records) - \count($rejected))->rejected($rejected),
    );
}
```

The marker interfaces (`ReadStepInterface`, `WriteStepInterface`, `TransformStepInterface`, `SplitterStepInterface`, `LinkerStepInterface`) only name the role; the `WorkflowStepType` of the definition is what the UI shows. Implementing `ExecutableWorkflowStepInterface` directly works too.

## Rules that avoid the usual mistakes

- **Keep `definition()` cheap and free of I/O.** It is called whenever the registry is built, in every request and worker that touches Fluxx. Build the graph from injected services; do the work in `execute()`.
- **Codes are identifiers.** The workflow code and the step codes are stored with every run and used by relaunches, the CLI and schedules (Headway targets `fluxx.workflow.<code>`). Use `snake_case`, keep them stable, never reuse a step code within a workflow.
- **One way in, one way out.** Start with a single root step and end with a single terminal step; where branches meet, add `WorkflowStepDefinition::join()`. A run with several terminal steps can stay `running` after its work is done, and `--sync` does not show it: test such graphs with a worker.
- **Make every step safe to run twice.** A retry or a relaunch runs the whole handler again, including the calls that succeeded before the failure. Prefer upserts and idempotent API calls, or use idempotence keys (`references/workflows.md`).
- **Database writes of a step are atomic by default**: the handler runs in the transaction that saves the step, and is rolled back if it throws. External calls are not undone. For a handler that spends minutes on external APIs, pass `transactional: false` and open your own transactions where several writes must succeed together.
- **Records are plain arrays**, `list<array<string, mixed>>`, stored as JSON between steps. Pass identifiers and the fields the next step needs, not entities or objects. For thousands of records, read them in a loop of batches instead of one huge step.
- **No retry without a policy.** A failing step is retried only when its definition or its workflow has a `WorkflowRetryPolicy`, only for **technical** errors, and at most `fluxx.runtime.defaults.max_global_retries` times. The `retry_strategy` of the Messenger transport never replays a step recorded as failed.
- **Say what kind of failure it is.** An error is technical (retried) unless it implements `WorkflowErrorInterface` with the business category (throw `Fluxx\Workflow\Error\BusinessWorkflowException`) or is one of the configured business classes (`InvalidArgumentException`, `LogicException`, `DomainException`, `OutOfBoundsException` by default). A business error fails the run at once: use it for bad data, not for an API that is down. For "come back later", throw `DeferredWorkflowException` with the time: the step waits without counting a retry.
- **A record-level problem is not a step failure.** When some records are refused, report them (`errorCount`, `StepReport::...->rejected()`) and let the step complete: the rest goes through, and the refused records show on the run page and in its report. Throwing fails the whole step and, if nothing retries it, the run (`failed`, or `partially_failed` when other steps had completed). To flag a run that completed but is not right, add a check step: its deviations end the run `completed_with_warnings`.
- **Concurrent runs are allowed unless you add a lock.** Pass `lock: new WorkflowExecutionLockConfiguration()` to the definition when two runs of the workflow must not overlap; a second launch then fails with `WorkflowExecutionLockConflict`.
- **Dates are UTC.** Fluxx stores and returns its dates in UTC whatever PHP's time zone. Format them in the user's zone when you display them.
- **The tables a workflow writes belong to the application, with their migration.** Map them with a Doctrine entity, or create them in a migration and keep them out of `doctrine:migrations:diff` (a `schema_filter`, or `--filter-expression`), otherwise the next diff proposes to drop them. Fluxx's own tables come from `switchyard:setup`, never from the application's migrations.

## Run it and check it

```bash
bin/console cache:clear
bin/console debug:container --tag=fluxx.workflow          # the workflow is registered
bin/console fluxx:workflow:run contacts_sync --sync        # runs every step in this process, prints the records
bin/console fluxx:workflow:run contacts_sync --parameter since=2026-11-01   # queued: a worker runs it
bin/console messenger:consume fluxx -vv                    # a worker, in another terminal
bin/console fluxx:run:list --workflow=contacts_sync --limit=5
bin/console fluxx:runtime:inspect                          # workers, queues, locks
```

`--sync` is the quickest way to check a new workflow's logic; then run it once through a worker, since that is how it runs in production. Parameters given with `--parameter key=value` (or by Headway) arrive in `$context->metadata()['parameters']`. The run, its steps, their input, output and errors are on `/switchyard/fluxx`, behind the firewall.

To start a run from application code, inject `Fluxx\Workflow\FluxxEngineInterface` and call `run('contacts_sync', trigger: 'api', metadata: ['parameters' => [...]])`; it returns the run id. To run it on a schedule, use Headway (the `switchyard` skill) or a cron calling `fluxx:workflow:run`.

## When a run failed or is stuck

Look before relaunching: `fluxx:run:list --status=failed`, then the run page (the failing step, its error category and message, its input). Fix the cause, then pick the narrowest relaunch:

```bash
bin/console fluxx:step:retry <run-id> <step-code> --reason="CRM was down"   # from that step on
bin/console fluxx:run:resume <run-id> --reason="..."                         # every step that did not complete
bin/console fluxx:run:retry <run-id> --reason="..."                          # the whole run again
```

These refuse a run that is still in progress; `--force` is for a worker that is truly gone. A run stuck in `running` with no worker activity is picked up by `fluxx:runtime:self-heal`, which Headway runs every 5 minutes when it is installed (otherwise schedule it). See `references/operations.md` for the statuses and the full procedures.
