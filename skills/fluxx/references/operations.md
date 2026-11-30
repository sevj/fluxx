# Running Fluxx in operation

Workers, retries, locks, statuses, relaunches and maintenance. Every command below is `bin/console <command>`; `--help` lists its options.

## Contents

1. [Workers and the Redis transport](#workers-and-the-redis-transport)
2. [Statuses](#statuses)
3. [Retries and error categories](#retries-and-error-categories)
4. [Relaunching, resuming, cancelling](#relaunching-resuming-cancelling)
5. [Locks](#locks)
6. [Maintenance: self-heal and pruning](#maintenance)
7. [Troubleshooting](#troubleshooting)

## Workers and the Redis transport

Each step is a `RunWorkflowStepMessage` on the Fluxx transport, a Redis stream. Run one or more workers:

```bash
bin/console messenger:consume fluxx --time-limit=3600 --memory-limit=256M
```

- **One consumer name per worker.** The DSN is `redis://host:port/<stream>/<group>/<consumer>`; give each worker process its own `<consumer>` (`.../fluxx/fluxx/worker1`, `worker2`), usually by setting `MESSENGER_TRANSPORT_FLUXX_DSN` per process. Two workers with the same consumer name share pending entries and confuse the runtime page.
- **Keep the stream and group names stable** across deploys: pending messages live in them.
- **Restart workers on deploy** (or use `--time-limit`), like any Messenger worker: they keep the old code in memory.
- Workers record a heartbeat; a worker silent for `worker_heartbeat_timeout_seconds` (120) shows as idle or offline. `fluxx:runtime:inspect` (or `--format=json`) lists workers, queues with their backlog, and locks.
- **Finishing started runs first.** With one transport, a burst of new runs delays every run's next step. Optionally declare a second transport for the steps of runs already started, consumed first:

  ```yaml
  # fluxx.runtime.continuation_transport_name: fluxx_continue
  framework:
      messenger:
          transports:
              fluxx_continue: '%env(MESSENGER_TRANSPORT_FLUXX_CONTINUE_DSN)%'   # same Redis, its own stream
  ```

  ```bash
  bin/console messenger:consume fluxx_continue fluxx      # continuation first
  ```

  Deploy the option and the new worker command together: continuations sent to a transport no worker reads would wait there.
- The transport's `retry_strategy` only re-delivers a message whose handling crashed before Fluxx recorded the step (a worker killed mid-step). It never replays a step recorded as failed: Fluxx's retry policy does that.

## Statuses

| Run status | Means |
| --- | --- |
| `pending` | created, first step queued |
| `running` | a step is running or queued |
| `retrying` | a step failed with a technical error and waits for its retry |
| `waiting` | a step waits on purpose: polling, a quota, a deferral, an idle loop |
| `completed` | every step completed |
| `completed_with_warnings` | completed, but a check step found deviations |
| `failed` | a step failed for good before any step completed |
| `partially_failed` | a step failed for good after others had completed |
| `cancelled` | cancelled by an operator |
| `relaunched` | replaced by a relaunch run |
| `payloads_pruned` | its stored records were pruned: it cannot be relaunched |

Step runs have the same statuses, minus `partially_failed` and `payloads_pruned`.

## Retries and error categories

What happens when a handler throws:

1. Fluxx classifies the error:
   - `WorkflowErrorInterface` decides when the exception implements it: `BusinessWorkflowException` is business, `DeferredWorkflowException` technical with a date.
   - With switchyard-contracts, an exception implementing its `CategorizedFailure` (even wrapped) says itself whether retrying helps.
   - Otherwise an instance of a class listed in `fluxx.error_classification.business_exception_classes` (`InvalidArgumentException`, `LogicException`, `DomainException`, `OutOfBoundsException` by default) is business.
   - Everything else is technical.
2. A **deferral** (`WorkflowDeferralInterface`, a `RetryLaterFailure`, a reached rate limiter) waits until its date without counting a retry.
3. A **technical** error is retried if the step's `retryPolicy`, or else the workflow's, exists, until `min(maxRetries, fluxx.runtime.defaults.max_global_retries)` attempts, with the policy's delay (`Fixed`, `Linear` or `Exponential` backoff from `delaySeconds`).
4. A **business** error, or a technical one with no retry left, fails the step and the run.

So:

- No `WorkflowRetryPolicy` anywhere means no retry at all.
- `max_global_retries: 0` disables every retry.
- Throw business errors for data that will not get better by retrying (an invalid record), so the run fails at once instead of retrying for nothing. Note that the default business classes include `InvalidArgumentException` and `LogicException`: a library throwing them for a transient reason fails the run without retry. Wrap such an error in a technical exception, or adjust `business_exception_classes`.
- A record-level problem is not a step failure: count it in `errorCount` and the report, and let the step complete.

## Relaunching, resuming, cancelling

Pick the narrowest one, after fixing the cause:

| Command | Does |
| --- | --- |
| `fluxx:step:retry <run> <step>` | new run that keeps the ancestors of `<step>` and replays it and its descendants. A step that also waits for or reads another branch cannot run in that relaunch: use `run:resume`. |
| `fluxx:run:resume <run>` | new run that keeps every completed step, whatever its branch, and restarts every step that did not complete. Picks a loop up at its first incomplete batch. |
| `fluxx:run:retry <run>` | new run of the whole workflow, from the same input |
| `fluxx:workflow:relaunch <run> --mode=full\|step\|branch\|resume [--step=] [--iteration=]` | the general form; `--mode=step --step=<loop> --iteration=37` restarts a loop from batch 37 |
| `fluxx:run:cancel <run>` | cancels an active run, as the button of the run page |

- Each takes `--reason="..."` (kept with the new run) and `--operator=`.
- They refuse a run still in progress (`pending`, `running`, `retrying`, `waiting`, `relaunched`). `--force` overrides it, and gives up the run's lock. Use it only when the worker that held the run is truly gone.
- A relaunch needs the stored records of the steps it keeps: after `fluxx:prune:payloads`, the run is `payloads_pruned` and cannot be relaunched.
- The same actions are on the run page for operators.

## Locks

- A workflow with a `lock` refuses a second concurrent run (`WorkflowExecutionLockConflict`).
- A lock is recovered automatically only from a run with no activity for its stale timeout (`staleTimeoutSeconds` of the lock, else `fluxx.runtime.defaults.stale_lock_timeout_seconds`, 1800).
- After a crash, free it sooner with `fluxx:runtime:release-lock --run-id=<run>`, or `--stale` for every stale lock, or from the runtime page.

## Maintenance

| Task | Command | Usual schedule |
| --- | --- | --- |
| Repair the runtime: prune dead workers, release stale locks, purge dead Redis consumers, reclaim pending messages, finish orphaned runs, resend lost loop batches and overdue polling attempts | `fluxx:runtime:self-heal` | every 5 minutes |
| Delete terminal runs older than 60 days | `fluxx:prune:runs [--older-than=60] [--workflow=] [--dry-run]` | nightly |
| Delete stored records of terminal runs older than 30 days (those runs can no longer be relaunched) | `fluxx:prune:payloads [--older-than=30] [--dry-run]` | nightly |
| Mail the daily recap | `fluxx:workflow:daily-recap [--dry-run]` | daily |
| Push to a Fluxx Observer | `fluxx:observer:push` | every 5 minutes, when `fluxx.observer` is set |

- With Headway installed, Fluxx hands it these tasks: self-heal, both prunings, and the Observer push when configured. Nothing more to do: tune or turn one off under `headway.product_tasks`.
- Without Headway, schedule them with cron.
- Align retention with how long operators may want to relaunch a run.

Individual repair commands, when you need only one: `fluxx:runtime:prune-workers`, `fluxx:runtime:purge-dead-consumers`, `fluxx:runtime:reclaim-pending`, `fluxx:runtime:release-lock`. `fluxx:runtime:reset --force` empties the Fluxx Redis streams and the runtime tables: never in production with runs in flight.

## Troubleshooting

| Symptom | Look at |
| --- | --- |
| A run stays `pending` or `running` and nothing happens | No worker on the transport: `fluxx:runtime:inspect` shows the queues and the workers. Check that the step messages are routed to the Fluxx transport and that a worker consumes it. |
| The whole run executes inside the HTTP request or the command | `RunWorkflowStepMessage` is not routed to an async transport. |
| `fluxx:workflow:run` says the workflow does not exist | The service is not tagged `fluxx.workflow` (`bin/console debug:container --tag=fluxx.workflow`), or the cache is stale. |
| The runtime page is empty or errors on Redis | `MESSENGER_TRANSPORT_FLUXX_DSN` missing or not the DSN of the transport named by `fluxx.runtime.transport_name`. |
| A step is retried for an invalid record | The error is classified technical: throw `BusinessWorkflowException`, or a configured business class. |
| A step fails at once on a transient error | It is classified business (a default business class such as `InvalidArgumentException`), or there is no retry policy. |
| A run with branches stays `running` after its last step | More than one terminal step: end the graph with a join. |
| A new launch is refused with a lock conflict | A previous run holds the lock: let it finish, or release it if its worker died. |
| Dates look a few hours off | Fluxx stores and returns UTC; rows written by an older Fluxx in an application not running in UTC are in that zone. |
| A loop fails with `loop_max_iterations` | The driver kept returning `next()`: raise `maxIterations`, or check that the cursor advances. |
| A polling step fails with `poll_timeout` | It waited `timeoutSeconds` from its first attempt. |
