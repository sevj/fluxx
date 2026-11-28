# Loops and polling steps — design

Status: draft for discussion. Target: Fluxx 1.22 (minor, backward compatible).

## 1. Goals

1. **Batch loops.** Process a large source page by page instead of loading everything in one
   `Read` step: bounded memory, bounded payloads, a relaunch that restarts from the failed batch.
2. **Pipelining.** Several batches in flight at once, each inner step on any worker:
   batch 3 is read while batch 2 is transformed and batch 1 is written.
3. **Polling.** A step that asks an external system "ready?" until it is, with a first-class
   `waiting` status instead of a deferral that shows as `retrying`.
4. Both must be **visible**: on the workflow graph, in active runs, in the run timeline and report.

Non-goals for 1.22: nested loops, fan-out of all batches at once when the total is known
(possible later through the driver), streaming runs that never end (use a scheduler).

Added in 1.23: `LoopControl::idle($seconds)` for a source the batches in flight refill. The driver's batch
waits as `waiting` and the driver is asked again with the same cursor; the loop ends when the driver finds
nothing while no other batch is in flight, at two consecutive checks (one is not enough: a batch can add
work after the driver read its source and before the driver's outcome is saved). Joins can also forward the
records of their branches (`join(..., forwardRecords: true)`).

## 2. How the engine works today (constraints)

- A workflow is a DAG of steps. `RunWorkflowStepMessage(runId, stepCode)` runs one step;
  `FluxxRuntime::runStep()` returns the downstream steps that became runnable and the handler
  dispatches them after commit.
- A step run is identified by `(workflow_run, step_name)`: `findLatestByWorkflowRunAndStepName`,
  `findCompletedByWorkflowRunAndStepNames`, `lockRunAndFindStepRunsOrdered` and the completion
  decider all key step runs by code.
- Payloads are addressed by `(workflow_run, target_step_name)`.
- Relaunch creates a **new run**, clones the preserved step runs and the payloads the entry steps
  need.
- Deferral = an exception implementing `WorkflowDeferralInterface`; the step run goes `retrying`.

The design keeps every one of these working for steps outside loops: a loop is **one node** of the
outer DAG, and inner step runs add one dimension, the iteration.

## 3. Defining a loop

```php
steps: [
    new WorkflowStepDefinition('open', 'Open export', WorkflowStepType::Read, $this->open),

    WorkflowStepDefinition::loop(
        code: 'batches',
        name: 'Contact batches',
        dependsOn: ['open'],
        maxIterations: 500,
        maxInFlight: 4,                 // default 1 = strictly sequential loop
        steps: [
            new WorkflowStepDefinition('read_batch', 'Read a batch', WorkflowStepType::Read, $this->readBatch),
            new WorkflowStepDefinition('map', 'Map', WorkflowStepType::Transform, $this->map, ['read_batch']),
            new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, $this->write, ['map'], concurrency: 1),
        ],
    ),

    new WorkflowStepDefinition('check', 'Check target', WorkflowStepType::Check, $this->check, ['batches']),
],
```

### Rules checked when the definition is built

- The inner graph has **one root, the driver** (`read_batch`), and **one terminal step**. An
  iteration is complete when its terminal step is.
- Inner step codes are unique across the whole workflow (they stay addressable by code in the UI,
  statistics and CLI).
- Inner steps depend only on inner steps; the loop's own `dependsOn` gates the first iteration.
  Inner steps may `reads` outer ancestors of the loop (e.g. a mapping table read before it).
- Outer steps depend on the loop code, never on inner steps, and cannot `reads` inner steps (an
  aggregate of every batch would defeat the point of batching). Counts go through the report.
- `maxIterations >= 1`, `1 <= maxInFlight <= maxIterations`. No loop inside a loop.
- The driver cannot be a join or a check step.

### Driver contract

The driver receives its position and the cursor returned by the previous iteration:

```php
public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
{
    $offset = $input->loopCursor()['offset'] ?? 0;     // null on iteration 1
    $page = $this->api->contacts(offset: $offset, limit: 2000);

    return new WorkflowStepResult(
        records: $page->items,
        loop: $page->hasMore
            ? LoopControl::next(['offset' => $offset + 2000], total: $page->pageCount)
            : LoopControl::done(),
    );
}
```

- `LoopControl::next(array $cursor, ?int $total = null)`: this iteration's records flow
  downstream, and iteration `n+1` may open with `$cursor`. `total` is a hint for progress only.
- `LoopControl::done()`: this iteration is the last one. Its records still flow downstream.
- A driver returning no `LoopControl` fails with a business error (`loop_without_control`).
- `$input->iteration()` gives the 1-based iteration to every inner step.

### Per-step concurrency

`concurrency` on an inner step caps how many iterations run that step at the same time:

| value | meaning |
|---|---|
| `null` (default) | bounded only by `maxInFlight` |
| `n > 1` | at most `n` iterations run this step at once |
| `1` | strictly ordered: iteration `i` waits for iteration `i-1` of this step |

The driver is always ordered: iteration `i+1` needs the cursor of iteration `i`.

## 4. Defining a polling step

```php
WorkflowStepDefinition::poll(
    code: 'export_ready',
    name: 'Export ready?',
    handler: $this->pollExport,
    dependsOn: ['request_export'],
    everySeconds: 30,
    timeoutSeconds: 7200,
),
```

```php
return $status === 'done'
    ? new WorkflowStepResult(records: [['url' => $url]], poll: PollOutcome::ready())
    : new WorkflowStepResult(poll: PollOutcome::notYet('Export at 64%'));
```

- `notYet(?string $message, ?DateTimeImmutable $retryAt = null)`: nothing is stored downstream, the
  step run goes `waiting`, the attempt is counted and the step is dispatched again after `everySeconds`
  (or at `retryAt`). The message is shown in active runs and the timeline.
- `ready()`: the step completes like any other; its records flow downstream.
- Past `timeoutSeconds` (measured from the first attempt) the step fails with a business error
  (`poll_timeout`), never retried.
- A technical error during an attempt follows the retry policy as today (`retrying`), then the
  polling resumes. `waiting` and `retrying` stay distinct.
- A polling step can sit inside a loop (one wait per batch).
- `WorkflowDeferralInterface` keeps working unchanged; the docs recommend `poll()` for waits that
  are expected.

## 5. Data model

### 5.1 New enum cases

```php
enum WorkflowStepType: string { /* ... */ case Loop = 'loop'; case Poll = 'poll'; }
enum WorkflowStepRunStatus: string { /* ... */ case Waiting = 'waiting'; }
enum WorkflowRunStatus: string { /* ... */ case Waiting = 'waiting'; }   // isActive(), hasStarted()
```

The run is `waiting` when at least one step run waits and none runs or retries (same rule as
`markRetrying()` today).

### 5.2 `fluxx_workflow_loop_run` (new)

One row per loop node per run. It is the **serialization point** of the scheduler: every decision to
open an iteration is taken under `SELECT ... FOR UPDATE` on this row.

| column | type | meaning |
|---|---|---|
| `id` | int | |
| `workflow_run_id` | int, FK cascade | |
| `loop_code` | varchar(180) | unique with `workflow_run_id` |
| `status` | varchar(30) | `running`, `completed`, `completed_with_warnings`, `failed`, `cancelled` |
| `max_iterations` | int | snapshot of the definition |
| `max_in_flight` | int | snapshot of the definition |
| `opened_count` | int | iterations opened so far (= highest iteration number) |
| `completed_count` | int | iterations whose terminal step completed |
| `next_cursor` | json null | cursor for iteration `opened_count + 1`; null while its driver predecessor runs |
| `last_iteration` | int null | set when a driver returns `done()` |
| `total_hint` | int null | last `total` returned by the driver |
| `failed_iteration` | int null | lowest iteration that failed; stops new openings |
| `started_at`, `finished_at` | timestamp | |

In-flight iterations = `opened_count - completed_count` (minus failed ones, see 6.4).

### 5.3 `fluxx_workflow_step_run` (new columns)

| column | type | meaning |
|---|---|---|
| `iteration` | int null | null outside loops |
| `loop_cursor` | json null | driver only: the cursor it received, so a relaunch can replay the batch |
| `poll_attempts` | int default 0 | polling steps |
| `poll_started_at` | timestamp null | first attempt, for the timeout |
| `poll_message` | text null | last `notYet()` message |

New index `(workflow_run_id, step_name, iteration)`.

The loop node itself also gets a **step run** (`step_type = 'loop'`, `iteration = null`) whose
status mirrors the loop run and whose counters aggregate the iterations. This is what keeps the
completion decider, the relaunch planner, the outer timeline and the statistics working without
knowing about iterations: for them the loop is one step.

### 5.4 `fluxx_workflow_payload` (unchanged)

No new column: a payload belongs to the iteration of the step run that produced it
(`source_step_run_id`). Inputs of an inner step are loaded by `(run, target_step_name)` joined on the
iteration of their source step run.

### 5.5 Migration

`migrations/upgrade-1.22.0-postgresql.sql`: one `CREATE TABLE`, `ALTER TABLE ... ADD COLUMN` with
null/default values, one index. Safe to replay (`IF NOT EXISTS`). Workers must be stopped, as for
1.19.

`RunWorkflowStepMessage` gains `?int $iteration = null`. Messages serialized by 1.21 lack the
property: the accessor reads it with `?? null` (an uninitialized readonly property is not set), so
queues do not need draining.

## 6. Scheduler

A new service, `LoopScheduler`, owns every decision about iterations. `FluxxRuntime` calls it and
stays the place where a single step runs. `runStep()` returns
`list<array{code: string, type: string, iteration: ?int}>`.

### 6.1 Loop becomes runnable

When the loop node's dependencies complete: create the loop run and its step run (`running`),
then open iteration 1 (driver, cursor null).

### 6.2 An inner step completes (iteration `i`)

In the transaction that saves the step outcome, with the loop run locked:

1. Inner downstream steps of iteration `i` whose inner dependencies (same iteration) are complete
   become runnable, subject to their `concurrency`.
2. If the step is the driver: store `next_cursor` (on `next()`) or `last_iteration = i` (on
   `done()`), and `total_hint`.
3. If the step is the terminal step: `completed_count++`; if a step with `concurrency` was waiting
   for this slot, the lowest waiting iteration becomes runnable.
4. **Open iterations** while all hold:
   `failed_iteration` is null, `last_iteration` is null, `next_cursor` is set,
   `opened_count - completed_count < max_in_flight`.
   Opening = create the driver step run of `opened_count + 1` with `loop_cursor = next_cursor`,
   clear `next_cursor`, `opened_count++`.
   If `opened_count` reaches `max_iterations` and the driver still returns `next()`, the loop fails
   with `loop_max_iterations` (business, not retried).
5. If `last_iteration` is set and `completed_count = last_iteration`: the loop completes, its step
   run is completed with aggregated counters, and the outer downstream steps of the loop code
   become runnable through the usual path.

Dispatching stays after commit, as today. A worker that crashes between commit and dispatch leaves
an iteration without a message: self-heal is extended to detect a running loop run whose in-flight
iterations have no pending, running or retrying step run, and re-dispatches them.

### 6.3 Retries and polling inside a loop

Unchanged, keyed by the step run `(run, step, iteration)`. `StepMessageDispatcher` and
`WorkflowRetryScheduler` pass the iteration along.

### 6.4 Failure

An inner step that fails for good sets `failed_iteration = min(failed_iteration, i)`. No iteration
opens afterwards. **Iterations already in flight run to completion** (they are independent
messages, and a consistent state is what makes the relaunch simple). When nothing is in flight any
more, the loop run and its step run fail, and the run ends `partially_failed` or `failed` through
the completion decider.

### 6.5 Cancellation

The cancellation synchronizer also cancels the loop run; inner step runs that have not started are
cancelled like any other step run.

### 6.6 Idempotence

In 1.22, inner steps cannot be idempotent: the definition is refused. A later version may allow it
with a key that includes the iteration and, for the driver, a hash of its cursor, so batch 12 never
reuses the outcome of batch 11.

## 7. Relaunch

| mode | behavior |
|---|---|
| full | new loop run from iteration 1 |
| from a step outside the loop | unchanged; the loop is one step |
| from the loop node | new loop run from iteration 1, outer ancestors preserved |
| **from iteration N** (new) | iterations `< N` preserved (their step runs cloned), loop run cloned with `opened_count = N-1`, iteration N reopened with the `loop_cursor` its driver had received |
| resume | a loop that did not complete resumes from its first incomplete iteration, as "from iteration N" |
| from an inner step | refused: relaunch the loop from the iteration to replay |

A resume replays every iteration from the first incomplete one, including iterations that completed
after it while it failed (with `maxInFlight > 1`): each iteration needs the cursor of the previous
one, and steps are already required to be safe to replay. Iterations before it are preserved.

Relaunching from iteration N does not need any payload produced before N: the cursor lives on the
step run. A loop relaunch therefore works even after `fluxx:prune:payloads`. It fails clearly when
iteration N was never opened, or when an iteration before N did not complete.

CLI: `fluxx:workflow:relaunch <run> --mode=step --step=batches --iteration=37`.

## 8. Reporting and statistics

- **Run report**: the step reports of an inner step are summed across iterations per object entry
  (created, updated, excluded, rejected); anomalies and rejected records are merged. The loop
  appears once on the critical path with its wall-clock duration.
- **Statistics**: per inner step code, aggregated over iterations; per loop: iteration count,
  average and p95 iteration duration, average in-flight.
- **Progress** (Redis store): keyed by run, step and iteration.

## 9. UI

- **Workflow graph**: the loop is one card of the workflow graph (orange tone, dashed border, loop
  badge, `max 500 · 4 in flight`). Below the graph, a dashed frame per loop draws its inner steps with
  the same graph layout, with its limits in the header. A polling step is a blue dashed card with
  its interval and timeout (full sentence in a tooltip). An inner step with a concurrency shows it.
- **Active runs**: inner steps never appear as steps of the run. A running loop shows its position
  (`batch 2/10`), the batches done, the batches in flight per inner step (`read_batch 4`, `map 3`,
  `write 2`) and its own progress bar; it counts for its share of batches in the run progress. A
  polling step shows `waiting` (hollow blue square), its attempts, the next attempt time and the last
  message.
- **Run timeline**: one row per step of the workflow graph. Under the loop row, one lane per inner
  step with one bar per batch on the run's time axis, each a link to that batch's step run. Then the
  batches: completed ones folded into ranges (the three latest stay apart), failed ones with their
  error and, for an admin on a finished run, *Relaunch from batch N*. Unfinished batches of a
  finished run show as cancelled.
- **Step run page**: `?iteration=N` shows one batch of an inner step: batch and loop in the header,
  the cursor received, and the relaunch form relaunches the loop from that batch. A polling step
  shows its "not yet" answers and last message.

All text goes through translations (en and fr): `workflow_show.loop_*`, `runs_active.loop_*`, `run_show.loop_*`, `step_run_show.loop_*`, `workflow_status.waiting`.

## 10. Code impact

| area | change |
|---|---|
| `WorkflowStepDefinition`, `WorkflowDefinition` | `loop()`, `poll()`, `concurrency`, validation, `innerSteps()`, lookups of inner steps by code |
| `WorkflowStepResult`, `WorkflowStepInput` | `loop`, `poll`; `iteration()`, `loopCursor()` |
| `FluxxRuntime` | iteration-aware step run and payload lookups, polling outcome, hand-off to `LoopScheduler` |
| `LoopScheduler` (new) | sections 6.1 to 6.5 |
| `WorkflowStepRunRepository`, `WorkflowPayloadRepository` | queries scoped by iteration; latest-by-code queries ignore inner step runs |
| `WorkflowRunCompletionDecider` | `waiting` state |
| `WorkflowRetryScheduler`, `StepMessageDispatcher`, `RunWorkflowStepMessage` | iteration |
| `WorkflowRelaunchPlanner`, `WorkflowRelaunchService` | iteration relaunch, loop run cloning |
| `WorkflowCancellationService`, `WorkflowRunAbandonmentDetector`, `OrphanRunFinisher`, self-heal | loop runs, `waiting` treated like a scheduled retry |
| `RunReportBuilder`, statistics | aggregation over iterations |
| `ActiveRunsViewFactory`, `RunTimeline`, `StepRunDetails`, templates | section 9 |
| `SynchronousFluxxEngine` (`--sync`) | runs iterations one after another, polls by sleeping `every` |

## 11. Tests

- Unit: definition validation, `LoopScheduler` decisions (opening rules, `maxInFlight`,
  `concurrency`, done/next, max iterations, failure with iterations in flight), completion decider
  with `waiting`, relaunch plans.
- Integration (PostgreSQL): two workers completing the driver and the terminal step of different
  iterations at the same moment never open the same iteration twice; resume and iteration relaunch
  end to end; poll timeout.
- Asynchronous runs with several workers, as the conventions already require for parallel branches:
  `--sync` cannot reveal ordering bugs.

## 12. Decisions

1. `done()` with zero records still runs the inner downstream steps of that iteration, on an empty
   input. Simpler and predictable.
2. `WorkflowStepDefinition::loop(..., pruneCompletedIterations: false)`: opt-in. When true, the
   payloads of an iteration are deleted once its terminal step completes, in the same transaction.
   The step runs, their counters, reports and the driver's `loop_cursor` stay, so the report and
   relaunch from an iteration keep working; only the per-batch record inspection is lost.
3. Relaunch clones the step runs of preserved iterations, one row per inner step per iteration.
   Volume is handled by the UI: folded ranges in the timeline, paginated iteration lists.
