# Writing workflows

Everything a workflow can declare, with the reasons behind the rules. Classes are in `Fluxx\Workflow\` unless the name says otherwise.

## Contents

1. [The definition](#the-definition)
2. [Step types](#step-types)
3. [What a step receives and returns](#what-a-step-receives-and-returns)
4. [Graph shapes: branches, joins, reading an ancestor](#graph-shapes)
5. [Idempotence, transactions, chunking](#idempotence-transactions-chunking)
6. [Loops: a source read batch by batch](#loops)
7. [Polling: waiting until something is ready](#polling)
8. [Quotas and "come back later"](#quotas-and-come-back-later)
9. [Check steps and run reports](#check-steps-and-run-reports)
10. [Parameters, metadata, starting a run from code](#parameters-metadata-starting-a-run)
11. [Locks: runs that must not overlap](#locks)
12. [With the other Switchyard products](#with-the-other-switchyard-products)

## The definition

```php
new WorkflowDefinition(
    code: 'contacts_sync',            // stored with every run, used by the CLI and schedules: stable snake_case
    name: 'Contacts sync',            // shown in the UI
    sourceSystem: 'Shop',             // shown in the UI, part of some lock keys
    targetSystem: 'CRM',
    steps: [/* WorkflowStepDefinition, ... */],
    lock: null,                       // Lock\WorkflowExecutionLockConfiguration: see "Locks"
    retryPolicy: null,                // Retry\WorkflowRetryPolicy for every step without its own
    description: null,                // one sentence, shown on the workflow page and to Headway
    category: null,                   // groups workflows in the UI
    report: null,                     // Report\WorkflowReportConfiguration: no run report without it
);
```

The constructor validates the graph and throws `InvalidArgumentException` with a precise message for: duplicate step codes, a dependency on an unknown step, a cycle, a step that `reads` something that is not its ancestor, a loop of the wrong shape. Building the definition once (`bin/console debug:container --tag=fluxx.workflow`, or running it with `--sync`) shows these errors early.

`WorkflowStepDefinition` takes, in order: `code`, `name`, `type` (`Fluxx\Entity\Enum\WorkflowStepType` or a custom type string), `handler`, then the named options `dependsOn`, `idempotence`, `retryPolicy`, `chunkSize`, `reads`, `transactional`, `concurrency`, `rateLimiters`. Use the factories `WorkflowStepDefinition::join()`, `::loop()` and `::poll()` for those three kinds.

## Step types

| `WorkflowStepType` | Use it for | Handler |
| --- | --- | --- |
| `Read` | Fetching from a source | any `ExecutableWorkflowStepInterface` (`Step\ReadStepInterface` names the role) |
| `Transform` | Mapping, filtering, enriching records | idem (`Step\TransformStepInterface`) |
| `Splitter` | Sending different records down different branches | idem (`Step\SplitterStepInterface`), with `branchOutputs` |
| `Write` | Writing to a target | idem (`Step\WriteStepInterface`) |
| `Linker` | Writing associations between objects written before | idem (`Step\LinkerStepInterface`) |
| `Check` | Comparing source and target after the work | must implement `Check\CheckStepInterface` |
| `Join` | Waiting for several branches | none: `WorkflowStepDefinition::join()` |
| `Loop` | Repeating inner steps batch by batch | none: `WorkflowStepDefinition::loop()` |
| `Poll` | Asking again until ready | any handler, through `WorkflowStepDefinition::poll()` |

The type drives the UI (label, colour) and a few rules (a check cannot be idempotent, a join does no work). The interfaces of `Step\` only add a name to the role: a handler that implements `ExecutableWorkflowStepInterface` directly is fine for every type except `Check`.

A handler implements:

```php
public static function staticCode(): string;   // an identifier of the handler class
public function code(): string;
public function name(): string;
public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult;
```

The step's code in the graph is the one given to `WorkflowStepDefinition`; the handler's `code()` and `name()` describe the handler. One handler class may serve several steps.

## What a step receives and returns

`Context\WorkflowContext $context`: `runId()`, `workflowCode()`, `workflowName()`, `sourceSystem()`, `targetSystem()`, `trigger()` (`manual`, `cli`, `headway`, `api`…), `batchId()`, `metadata()` (the run's metadata; parameters are in `metadata()['parameters']`).

`Step\WorkflowStepInput $input`, the output of the steps this one depends on:

| Method | Gives |
| --- | --- |
| `mergedRecords()` | every upstream record, merged in one list |
| `recordsFrom('code')` | the records of one upstream step |
| `groupedRecordsBySource()` | `['code' => records, ...]` |
| `hasPayloadFrom('code')`, `isEmpty()` | whether something arrived |
| `recordsFromAncestor('code')` | the output of an ancestor declared in `reads` (loaded on each call: keep the result) |
| `iteration()`, `loopCursor()` | inside a loop: the batch number, and for the driver the cursor of the previous batch |

`Result\WorkflowStepResult`, every argument named and optional:

```php
new WorkflowStepResult(
    records: [['id' => 42, 'email' => 'a@example.com']],   // list<array<string, mixed>>, JSON-serializable, to the next steps
    metadata: ['cursor' => 'abc'],                          // stored with the step run, shown on its page
    processedCount: 120, successCount: 118, errorCount: 2,  // counters of the step run
    branchOutputs: ['write_a' => new Result\WorkflowStepOutput(records: $a)],   // records per downstream step
    report: Report\StepReport::objects('Contacts')->updated(118),               // see "run reports"
    checkReport: null,     // check steps
    loop: null,            // loop drivers: Loop\LoopControl
    poll: null,            // polling steps: Poll\PollOutcome
);
```

Records are stored between steps (in chunks of `fluxx.runtime.defaults.max_payload_records`, 1000 by default). Keep them small and plain: identifiers, the fields the next step needs, no objects. A downstream step that needs fresh data can read it again from the source.

## Graph shapes

```php
steps: [
    new WorkflowStepDefinition('read', 'Read', WorkflowStepType::Read, $this->read),
    new WorkflowStepDefinition('write_contacts', 'Write contacts', WorkflowStepType::Write, $this->writeContacts, dependsOn: ['read']),
    new WorkflowStepDefinition('write_companies', 'Write companies', WorkflowStepType::Write, $this->writeCompanies, dependsOn: ['read']),
    WorkflowStepDefinition::join('written', 'Contacts and companies written', ['write_contacts', 'write_companies']),
    new WorkflowStepDefinition('link', 'Link contacts to companies', WorkflowStepType::Linker, $this->link,
        dependsOn: ['written'], reads: ['write_contacts', 'write_companies']),
],
```

- Steps whose dependencies are all completed run in parallel, on any worker.
- **One root, one terminal step.** With several terminal steps a run can stay `running` once its work is done, and only shows with real workers, not with `--sync`.
- **Join** where branches meet. A join does no work and loads nothing; `join(..., forwardRecords: true)` passes the branches' records on, merged in branch order.
- **`reads`** lets a step read any ancestor's output, not only its direct dependencies, so the graph can stay simple with joins while each data dependency is explicit. Reading a step not declared in `reads`, or not an ancestor, fails.
- **Splitting**: return `branchOutputs` keyed by downstream step code; a downstream step without an entry gets the step's `records`.

## Idempotence, transactions, chunking

- **Idempotence** skips a step whose work was already done with the same input: give the definition `idempotence: new Step\WorkflowStepIdempotence()` and make the handler implement `Step\IdempotentWorkflowStepInterface::idempotenceKey($context, $input): ?string` (a hash of the input, a business key; `null` disables it for this run). A step run with the same key that completed before is reused instead of executed. Check steps, polling steps and the inner steps of a loop cannot be idempotent.
- **Transactions**: by default the handler runs inside the transaction that records the step's outcome, so its writes to the application's database are rolled back if it throws. Pass `transactional: false` for a handler that spends minutes on external calls, to avoid a transaction held open that long; its writes then stay when it fails.
- **`chunkSize`** overrides `max_payload_records` for one step's stored output.

## Loops

A loop reads a source batch by batch (pages of an API, chunks of a table) instead of loading everything in one step. Each iteration runs the loop's inner steps on one batch; the first inner step, the **driver**, says whether another batch follows.

```php
WorkflowStepDefinition::loop(
    code: 'pages',
    name: 'Contact pages',
    dependsOn: ['start'],
    maxIterations: 500,            // a safety cap: reaching it while the driver still says next() fails the loop
    maxInFlight: 4,                // batches processed at once; 1 (default) runs them one after another
    steps: [
        new WorkflowStepDefinition('read_page', 'Read a page', WorkflowStepType::Read, $this->readPage),
        new WorkflowStepDefinition('map', 'Map', WorkflowStepType::Transform, $this->map, dependsOn: ['read_page']),
        new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, $this->write, dependsOn: ['map'], concurrency: 1),
    ],
),
```

```php
// ReadPageStep::execute(): the driver.
$offset = $input->loopCursor()['offset'] ?? 0;          // null on the first batch
$page = $this->api->contacts(offset: $offset, limit: 500);

return new WorkflowStepResult(
    records: $page->items,
    loop: $page->hasMore
        ? LoopControl::next(['offset' => $offset + 500], total: $page->totalPages)   // total: a progress hint
        : LoopControl::done(),                                                       // this batch is the last; its records still flow
);
```

Rules (the definition refuses the rest):

- Other steps depend on the loop, never on its inner steps. Inner steps depend only on each other, may `reads` ancestors of the loop, and an inner step reading another inner step reads its own batch.
- One driver (the only inner root) and one terminal inner step. The driver runs one batch at a time and cannot be a join, check or poll step.
- `concurrency: 1` on an inner step runs it batch after batch, in order (writes that must not interleave); without it, up to `maxInFlight` batches run it at once.
- Inner steps cannot be idempotent; loops cannot be nested.
- A queue that batches refill: the driver returns `LoopControl::idle($seconds)` when it finds nothing yet; it is asked again later with the same cursor. The loop ends when the driver still finds nothing, twice in a row, while no other batch is in flight.
- `pruneCompletedIterations: true` deletes each batch's stored records once it completes, for long loops.
- A failed batch stops new batches; those in flight finish, then the loop fails. `fluxx:workflow:relaunch <run> --mode=step --step=pages --iteration=37` restarts from batch 37 with the cursor it had.

## Polling

A polling step asks an external system whether something is ready (an export, a job), and waits between attempts without counting retries.

```php
WorkflowStepDefinition::poll(
    code: 'export_ready',
    name: 'Export ready?',
    handler: $this->exportReady,
    dependsOn: ['request_export'],
    everySeconds: 30,
    timeoutSeconds: 7200,          // from the first attempt; then the step fails with the business error poll_timeout
),
```

```php
// ExportReadyStep::execute()
$exportId = $input->recordsFrom('request_export')[0]['export_id'];
$status = $this->api->exportStatus($exportId);

return 'done' === $status->state
    ? new WorkflowStepResult(records: [['url' => $status->url]], poll: PollOutcome::ready())
    : new WorkflowStepResult(poll: PollOutcome::notYet(\sprintf('Export at %d%%', $status->percent)));
    // PollOutcome::notYet($message, $retryAt) may choose the next attempt itself
```

While it waits, the step and the run are `waiting` (not `retrying`), with the attempts and the message on the run page. A technical error during an attempt follows the retry policy, then polling goes on. Polling steps cannot be idempotent.

## Quotas and "come back later"

- **Rate limiters**: `rateLimiters: ['crm']` on a step names services tagged `rate_limiter` (`framework.rate_limiter` limiters, by name); a name ending in `*` matches every limiter it starts. They are checked before each run of the step (each batch in a loop); one reached, the step waits as `waiting` until the limiter frees a call, with no retry counted. The application's limiters are consumed; limiters owned by another product (tagged with an `owner`, such as Signalbox's `signalbox.<client>.<window>`) are only checked. A handler can declare its limiters itself with `Step\RateLimitedStepInterface`. Create a limiter shared by the whole application without a key (`$factory->create()`): a key fills a different bucket. When each key has its own quota, a service implementing `Fluxx\Runtime\RateLimiter\RateLimiterKeysInterface` names the keys, and the runtime page shows one line per key.
- **Deferral**: throw `Error\DeferredWorkflowException('CRM in maintenance', new \DateTimeImmutable('+30 minutes'))` (or any exception implementing `Error\WorkflowDeferralInterface`): the step runs again at that time without counting a retry.
- With switchyard-contracts installed, an exception implementing its `RetryLaterFailure` (Signalbox's held calls, a partner's 429), even wrapped, waits until its `retryAt()` the same way.

## Check steps and run reports

A **check step** runs after the work and compares source and target. Its handler implements `Check\CheckStepInterface` (an `ExecutableWorkflowStepInterface` with nothing more) and returns a `CheckReport`:

```php
return new WorkflowStepResult(checkReport: new CheckReport([
    new CheckResult(
        name: 'Contacts with the same email in the shop and the CRM',
        outcome: [] === $different ? CheckOutcome::Ok : CheckOutcome::Deviation,
        expected: (string) $shopCount,
        actual: (string) ($shopCount - \count($different)),
        samples: \array_slice($different, 0, 20),     // keys, strings or numbers, 20 at most
        subject: 'Contacts',
        hint: 'A contact differs when the CRM refused its update.',
    ),
]));
```

A check only reads. It never fails the run: deviations end it `completed_with_warnings`, listed on the run's page and in the suite's digests. A condition that must stop the run belongs in a regular step that throws. A check step that returns no result fails.

A **run report** is built for every run that ends `completed` or `completed_with_warnings`, when the definition has `report: new Report\WorkflowReportConfiguration()` (optionally with section classes, see `extending.md`). Each step describes what it did through `report:`:

```php
StepReport::objects('Contacts')->read(1200);
StepReport::objects('CRM contacts')->created(20)->updated(1150)
    ->excluded('No email', 30)                                  // a reason and a count
    ->rejected([['key' => '42', 'message' => 'Invalid phone']]) // record by record
    ->anomaly('Unknown owners', ['jdoe' => 12]);                // lines => counts
StepReport::links('Contacts → Companies')->created(120)->removed(3);
```

`object('...')` or `link('...')` starts another entry in the same report; counters apply to the last one. Route `Fluxx\Workflow\Message\BuildRunReportMessage` to the Fluxx transport like the step messages. `fluxx:run:report <run-id>` builds a report again.

## Parameters, metadata, starting a run

- From the CLI: `fluxx:workflow:run contacts_sync --parameter since=2026-11-01 --parameter dry=1` puts `['since' => '2026-11-01', 'dry' => '1']` in `$context->metadata()['parameters']`. Values are strings unless they are JSON (`--parameter filters='{"status":"active"}'`). `--batch-id` and `--trigger` are stored with the run.
- From code: inject `FluxxEngineInterface` and call `run(string $workflowCode, string $trigger = 'manual', ?string $batchId = null, array $metadata = []): string`, which returns the run id. Put parameters under `$metadata['parameters']` so steps find them in the same place. It throws `Lock\WorkflowExecutionLockConflict` when a lock is held.
- Synchronously, in the current process (tests, small one-off jobs): `SynchronousFluxxEngineInterface::runWithResult(...)` returns a `SynchronousWorkflowResult` with `runId()` and the final `records()`.
- On a schedule: Headway lists every workflow as the target `fluxx.workflow.<code>`; or a cron calling `fluxx:workflow:run <code>`.

## Locks

Without a lock, two runs of the same workflow may run at once. Add one when they must not:

```php
use Fluxx\Entity\Enum\WorkflowExecutionLockScope;
use Fluxx\Workflow\Lock\WorkflowExecutionLockConfiguration;

lock: new WorkflowExecutionLockConfiguration(
    scope: WorkflowExecutionLockScope::Workflow,   // or WorkflowSource, WorkflowSourceTarget, WorkflowBusinessPartition
    businessPartitionMetadataKey: null,            // WorkflowBusinessPartition: a key of the run's metadata, e.g. 'tenant'
    staleTimeoutSeconds: 900,                      // a lock of a run inactive this long can be taken over
),
```

- `WorkflowBusinessPartition` locks per value of a run metadata key, read at the top level of the run's metadata (not under `parameters`): start such runs from code with that key set.
- A second launch while the lock is held fails with `WorkflowExecutionLockConflict`; the CLI reports it.
- Keep `staleTimeoutSeconds` above the longest step and the longest wait in the queue: a lock is taken over only from a run inactive that long. After a crash, `fluxx:runtime:release-lock --run-id=<id>` or the runtime page frees it sooner.

## With the other Switchyard products

These need the other product installed (and switchyard-contracts); the `switchyard` skill covers installing them.

- **Calling a partner through Signalbox**: `Fluxx\Switchyard\Link\PartnerCallStep` gives the step's work the partner's Signalbox client, already authenticated; every call is logged by Signalbox with the step as its cause, and the client's quotas are checked before the step runs.

  ```php
  // constructor: private HttpClientInterface $crmClient   (Signalbox's client "crm", autowired by argument name)
  new WorkflowStepDefinition('push', 'Push to the CRM', WorkflowStepType::Write,
      new PartnerCallStep('push', 'crm', $this->crmClient, static function (HttpClientInterface $crm, WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult {
          foreach ($input->mergedRecords() as $record) {
              $crm->request('PUT', 'contacts/'.$record['id'], ['json' => $record]);
          }
          return new WorkflowStepResult(processedCount: \count($input->mergedRecords()));
      }),
      dependsOn: ['map']),
  ```

  `Fluxx\Switchyard\Link\FileDropStep('drop', '<channel>', $channelFiles, fn (FilesystemOperator $files, $context, $input) => ...)` does the same for a Signalbox file channel.
- **Reading what Tollbooth received** (a source declared with `pull: true`): inject `Fluxx\Switchyard\Inbound\InboundReceptions` and use `$this->inbound->read('price_lists', limit: 100, lease: '1 hour')` as a Read step's handler. Each record is one reception (`reception`, `source`, `received_at`, `reference`, `external_id`, `content_type`, `size`, `metadata`); `$this->inbound->open($context, $record)` streams its content (close it), `reject($context, $record, $reason)` fails one reception, `renew($context)` extends the lease. The run's end marks the receptions handled, failed or given back. One reading step per workflow; schedule the workflow, since nothing reads a pull source otherwise.
- **Alerts**: a run that ends failed or partially failed emits `fluxx.run.failed` / `fluxx.run.partially_failed` signals for Flagman, without any code.
