# Changelog

All notable changes to the **fluxx** workflow bundle are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). See the *Versioning* section
of `README.md` for the definition of the public API.

## [Unreleased]

## [2.8.0] - 2026-12-10

### Added
- Fluxx gives two sections to the suite's digests (Flagman), through switchyard-contracts'
  `Digest\DigestSectionProviderInterface`: **Runs** (the runs of the period by status, the average step, and the
  runs that failed or ended with warnings, with a link to each) and **Workflows** (the runs and failures of each
  workflow), for any period, in the reader's language. They are registered
  when switchyard-contracts 1.8 is installed.

### Removed
- The daily recap: the `fluxx:workflow:daily-recap` command, the "Daily recap" tab of the configuration screen, its
  e-mail and its settings. Flagman's digests take over, with Fluxx's Runs and Workflows sections. The configuration
  screen keeps the runtime defaults alone, and `/switchyard/fluxx/settings` leads to it. Fluxx no longer requires
  `symfony/mailer`. The command and the screen were operator tools, outside the public API.

### Upgrade notes
- Remove the cron line that ran `fluxx:workflow:daily-recap`: the command no longer exists. To keep the recap, create
  a daily digest in Flagman (`/switchyard/flagman/digests`) with Fluxx's Runs and Workflows sections, to the recap's
  recipients. The recap's settings stay in `fluxx_setting` under `daily_workflow_recap`, read by nothing; the row can
  be deleted.

## [2.7.0] - 2026-12-09

### Added
- `fluxx_list_workflows`: every workflow with its runs over a window (failed, failure rate, warnings, still
  going, last failure) and its latest run whatever its date, the most failures first, then those that did not run.
- `fluxx_list_runs` and `fluxx_get_run`, offered to coding agents through the suite's MCP server
  (switchyard-kit 1.10) to users who can open Fluxx: the runs of a window filtered by workflow, status or error, and one
  run step by step with the failing step's error class, message and category (business or technical), what started
  it in another product and its reference for `switchyard_get_object`. No payload and no launch parameter. Nothing to
  configure; the tools appear once the kit's MCP server is on.

## [2.6.2] - 2026-12-09

### Fixed
- In the workflows list, a long source or target system (a producer's full name) no longer spills into the next
  column: it is cut short with an ellipsis, and its full name shows on hover.

## [2.6.1] - 2026-12-06

### Fixed
- The system health works out each of its facts (database size, cache and log directory sizes, disk, migrations) only
  when a page shows it. The alert signals and the suite's health read the checks alone, and the suite's general page
  shows the migrations only, the other facts being the suite's own: each call paid for a walk through `var/cache` and
  `var/log`, a second read of the database size and a count of the failed messages nothing showed.

## [2.6.0] - 2026-12-06

### Added
- Every route of Fluxx carries the suite's route zone in its defaults, `_zone: Switchyard` and `_subzone: Fluxx`, so a tool
  that groups the application's routes, such as Hotbox, files them under Switchyard › Fluxx with nothing for the host to declare.
- With switchyard-contracts 1.7, a step's cause also names the workflow it belongs to (`fluxx:workflow:{code}`,
  `CurrentOriginProviderInterface`). Signalbox counts the step's calls on that workflow's link, one row per workflow
  instead of one per run. The run is read once per run, not per call.

### Changed
- Fluxx's home page tells the day, in the form every Switchyard product now shares: the verdict with the day's runs
  and those going on, the runs hour by hour since midnight with the failures in red (switchyard-ui's `sy_pulse()`),
  the failing workflows to handle (five, then a link to all of them; when there are none, whether today's failures
  were each followed by a success) and, under "Right now", the runs going on then the latest that ended. The day is
  read in one query grouped by hour; the runs going on and the latest that ended in two.

### Upgrade notes
- The home page needs switchyard-ui 1.8 (`sy_pulse()`, `Switchyard\Ui\Chart\DayPulse`).

### Fixed
- The health page no longer counts the failed messages in `messenger_messages` when that table does not exist: on
  PostgreSQL the query was logged as an error every minute, and would abort a transaction it ran in.
- The health page looks for the transport and migrations tables with one query each, on the table's name, instead of
  listing every table of the database in four queries: a host that boots the kernel for each request (php-fpm, `php -S`)
  paid that on every page showing the system block.
- The statistics page no longer reads the duration of every run of the period to show their average and 95th
  percentile: the database counts and sums them, then returns the one duration at the 95th percentile.
- Fluxx's home reads the workers of its transport once, not twice (the run board and the runtime snapshot of the
  suite's health): the repository keeps them for the request, five seconds at most for long-lived workers.
- A run's page reads the run once: a run already loaded in the request is found among the entities Doctrine manages
  before it is read again by its run id.

## [2.5.0] - 2026-12-04

### Added
- The runtime page shows the counters of a rate limiter that is consumed with keys, one line per key with its label:
  a service implementing `Fluxx\Runtime\RateLimiter\RateLimiterKeysInterface` names them, as Symfony cannot list
  them. Until now such a limiter always showed as unused. Nothing changes for a limiter without declared keys.

## [2.4.1] - 2026-12-04

### Changed
- Fewer queries on the suite's pages and on a run's page. The runs other products name as their cause are read
  together instead of one by one, as are the runs that several steps or calls started, and the system health is read
  once when several parts of a page ask for it (switchyard-kit 1.7.1).
- Requires switchyard-kit 1.7.1.

## [2.4.0] - 2026-12-01

### Added
- The links that start a workflow show what went through them when the workflow is started by a host's code: a
  run whose cause is another product's object (a Tollbooth reception a source's handler started it from, an API
  call) counts on the `starts` link from that object, which the suite brings back to the declared end (the source,
  the API). A run Headway scheduled is counted by Headway, and a source Tollbooth starts a workflow for itself is
  counted once (switchyard-kit 1.7).

### Upgrade notes
- Requires switchyard-kit 1.7.

## [2.3.0] - 2026-12-01

### Added
- A loop can name an `output` (`WorkflowStepDefinition::loop(..., output: '<inner step>')`): the records that inner
  step produces in every batch add up, and the steps after the loop read them by naming the loop in their `reads`,
  batch 1 first. Pruning keeps them; a resume or a relaunch from batch N keeps one output per batch, carrying the
  output of the batches before it. Reading a loop that declares no output is still refused, with a message that
  points to `output`, and so is an inner step reading its own loop. A batch whose output is missing (payloads purged
  while the run went on) fails the step that reads it instead of reading as a batch with nothing; the output may be
  a join that forwards its records; the loop's step run page lists its output once, as output.
- A step's cause names its run as unit of work (switchyard-contracts' `CurrentWorkProviderInterface`): Signalbox
  groups the calls of a run under it. Fluxx's cause provider now comes before Tollbooth's, so a workflow run while
  an API call is served groups what it sends under its run, and the run links to the call ("Started by").
- A run's link in another product carries its status (`ReferenceState`): Signalbox writes `efficy_sync #412 ·
  running` next to the calls of a run going on.
- The run page has one tab per section another product gives for the run (switchyard-contracts'
  `ObjectSectionProviderInterface`): **Partner calls** with its count when Signalbox is installed, drawn with
  switchyard-ui's `sy_section()`. The products are asked when the page loads and when that tab refreshes, every
  5 seconds while the run goes on, never on the live refresh of another tab.
- On the suite's activity page (switchyard-kit 1.6), Fluxx gives every run that ended over the last week, page by
  page, and the runs going on, kept at the top until they end; each run is the subject of its line and belongs to
  what started it, so the other products write under it what it caused. "Needs attention only" asks Fluxx for the
  runs that failed, partially failed or are retrying. A relaunch is the line of the run it started.

### Changed
- A run's trigger and what started it show the product's mark where they name one ("tollbooth", "headway"), on the
  runs list, the active runs, a workflow's executions, the run, the step and the report; a sentence that names a
  product shows its mark too.

### Upgrade notes
- Run `switchyard:setup`: it adds two indexes to `fluxx_workflow_run` (on `finished_at`, and on `status` and
  `created_at`), which the activity page reads by.
- Requires switchyard-kit 1.6 and switchyard-ui 1.7; with switchyard-contracts installed, 1.6 or later.

## [2.2.0] - 2026-12-01

### Added
- A lock conflict says when to try again. With switchyard-contracts installed, the conflict `FluxxEngine::run()`
  throws when another run holds the workflow's lock is a `RetryableWorkflowExecutionLockConflict`, which implements
  switchyard-contracts' `RetryLaterFailure`: `retryAt()` is now plus `fluxx.runtime.defaults.lock_conflict_retry_seconds`
  (30 by default) and `reason()` reads `run <active run> is running on <lock key>`. Another Switchyard product that
  starts a workflow can hold its work until then instead of failing it (Tollbooth's inbound receptions, see
  switchyard's `docs/design/inbound-held.md`). The same goes for a lock conflict lost at flush, when two runs start at
  the same instant.

### Changed
- A step that starts another run, and meets that workflow's lock, now waits (`Waiting`, the conflict's reason as
  message, no retry counted) and runs again after `lock_conflict_retry_seconds`, as for any `RetryLaterFailure`,
  instead of going through its retry policy. It waits at most `fluxx.runtime.defaults.lock_conflict_max_wait_seconds`
  (1800 by default, the default stale lock timeout): after that, the conflict is an error again (retry policy, then
  failure), so neither a worker nor a synchronous run (`SynchronousFluxxEngine`) waits without end for a long run.
- When the lock belongs to the run whose step starts the new run, or to one of its ancestors (followed through the
  `fluxx:step:<run>/<step>` causes), the conflict is the plain `WorkflowExecutionLockConflict`, which does not wait:
  that run is itself waiting for the step, and would never release its lock. A host that passes its own `cause` when
  it starts a workflow from a step bypasses this check.
- `SynchronousFluxxEngine` records the step it runs as the current step (`StepInProgress`), as a worker does: a run
  started from a step of a synchronous run now has that step as its cause. `StepInProgress` keeps a stack, so a
  synchronous run started inside a step gives the outer step back when it ends. The maximum wait counts from the
  first wait for a lock (`held.lock_since` in the step's metadata), not from an earlier wait for a quota.
- `WorkflowExecutionLockConflict` is no longer `final`: the retryable conflict extends it, so code that catches it
  (Fluxx's commands, relaunch screens, a host's own code) keeps catching every conflict, with the same accessors and
  message.

### Upgrade notes
- Nothing to do. Without switchyard-contracts, conflicts are thrown as before. A host whose steps start workflows that
  may be locked now sees those steps wait, up to `lock_conflict_max_wait_seconds`, instead of retrying at once; in a
  synchronous run, the calling process waits as long.

## [2.1.1] - 2026-12-01

### Fixed
- `switchyard:setup` (and `fluxx:setup`) no longer fails on a database coming from Fluxx 1.21 or older with
  `column "iteration" does not exist`. The 2.0.1 step that gives step runs their unique slot read the `iteration`
  column, which Fluxx 1.22 added, and only `upgrade-1.22.0-postgresql.sql` used to create it. The step now adds
  the columns and the index of 1.22 first when they are missing, so the upgrade from 1.x runs in one go, with
  `switchyard:setup` as with the SQL `--dump-sql` prints. A database already at 1.22 or later sees no change.
- `fluxx:user:migrate` no longer says there is no `fluxx_user` table, and copies nobody, in an application that
  sets `doctrine.dbal.schema_filter` to keep the Switchyard tables out of `doctrine:migrations:diff` (as the
  Switchyard installation guide suggests), nor fails creating `switchyard_user` again because the same filter
  hid it from the suite's user store. The migration now runs without that filter, as `switchyard:setup`
  already does for the products' tables.

### Upgrade notes
- Coming from Fluxx 1.x, `upgrade-1.22.0-postgresql.sql` is no longer needed before `switchyard:setup`; applying
  it anyway does no harm.

## [2.1.0] - 2026-12-01

### Added
- A run's page shows what it started in the other Switchyard products, and so does each step's page: the calls a
  step made through Signalbox, the alerts Flagman raised about the run, and anything else a product reports as
  caused by the run or one of its steps. It is switchyard-kit's "Started" block (`sy_caused()`); a product shows up
  there once it implements switchyard-contracts' `CausedObjectsProviderInterface`. Nothing shows when nothing was
  started.

### Upgrade notes
- Needs switchyard-kit 1.5.

## [2.0.1] - 2026-11-30

### Fixed

- A step no longer runs twice when two workers handle its message at the same time. That happens when two
  parallel branches end together (each sees the other done and both send the step that joins them), or when
  Messenger delivers a message again (a pending message reclaimed, a lost step sent again). Both workers used
  to read that the step had not started and both executed it, which for a write step means the same records
  sent twice to the target system. Now only one of them records the step run and executes it, the other
  stops without doing anything. The same goes for a step waiting for its retry, a relaunched step and a loop
  batch: of two workers resuming it, only one does.

### Upgrade notes

- Run `bin/console switchyard:setup` (or `fluxx:setup`). It adds an `iteration_key` column and a unique
  index to `fluxx_workflow_step_run`. If an earlier race already recorded a step twice in a run, the latest
  step run keeps its place and the older one stays in the history under a key of its own: nothing is deleted.
  A host applying SQL by hand runs the statements `switchyard:setup --dump-sql` prints.

## [2.0.0] - 2026-11-30

Fluxx joins the Switchyard suite: its back office is redrawn with the suite's shared components inside
switchyard-kit's shell, under `/switchyard/fluxx`, and it plugs into the suite pages and into a Switchyard
scheduler (Headway). Every feature of the 1.x back office is kept. Fluxx no longer keeps its own users: the
suite's are the only ones, and a host coming from Fluxx 1.x reads the upgrade notes below.

This release gathers what was published as 2.0.0 to 2.7.0, which no host installed: those tags are
replaced by this one.

### Added
- One install for every Switchyard product: `bin/console switchyard:setup` (switchyard-kit) now creates and updates
  Fluxx's tables too, and `bin/console fluxx:setup [--dump-sql]` does it for Fluxx alone. Both read the tables from
  Fluxx's entities with Doctrine's SchemaTool, never drop a table and never touch the other tables of the
  database. `migrations/*.sql` stay for one more minor version for those who apply them by hand.
- `fluxx.entity_manager`: the Doctrine entity manager that maps Fluxx's entities (the default one when null), and
  so the connection of its tables.
- `fluxx.table_prefix` (`fluxx_` by default): the prefix of Fluxx's tables, and of their indexes and unique
  constraints. The SQL Fluxx writes by hand follows it (`Fluxx\Persistence\FluxxTables`).
- Switchyard: a run that ends (completed, failed or cancelled) dispatches switchyard-contracts' `TargetFinished`
  once saved, so a scheduler that started it (Headway) ends its own run at once instead of on its next poll.
- Quotas: `WorkflowStepDefinition`'s `rateLimiters` (and `poll()`'s) names the rate limiters checked before each
  run of the step, or each batch in a loop (`'hubspot'`, `'signalbox.loopline.*'`). One reached, the step waits
  as `waiting` until it frees a call, with no retry nor polling attempt counted (`WorkflowStepRun::markHeld()`,
  `held` in its metadata). The application's limiters are consumed; those tagged with an `owner` (Signalbox's) are
  only checked. `PartnerCallStep` checks its client's Signalbox limits by default (`RateLimitedStepInterface`). A
  step that throws switchyard-contracts' `RetryLaterFailure` (^1.5), even wrapped, waits until its `retryAt()`.
- The suite's links (switchyard-contracts' experimental `Link`, drawn by switchyard-kit's yard plan), read from the
  steps of each workflow without running it: the step that reads a Tollbooth source (`InboundReceptions::read()`)
  declares `reads`, and two new step types declare `calls`. `Fluxx\Switchyard\Link\PartnerCallStep` gives its
  work a partner's Signalbox client (`new PartnerCallStep('publish', 'wholesale_portal', $wholesalePortalClient,
  fn (HttpClientInterface $client, WorkflowContext $context, WorkflowStepInput $input) => …)`), and
  `FileDropStep` a Signalbox file channel. A step of your own declares its links with `LinkedStepInterface`, or
  with a `#[Link]` attribute on its class, which starts from every workflow that uses it. A run recorded as a
  cause by another product (a Signalbox call made by a step) counts for its workflow.
- Two state alert types for an alerting product such as Flagman: `fluxx.worker.none` (no worker reads the
  queue) and `fluxx.run.stuck` (a run that has not moved for N minutes, 30 by default, by workflow).
- A "Create an alert" link on a workflow's page, when an alerting product offers one (switchyard-kit's
  `sy_alert_rule_url()`, switchyard-contracts ^1.4). Needs that kit.
- A home page, now Fluxx's entry point (`fluxx_home`) and the first item of its menu: what needs someone
  (health checks not fine, runs that failed over the last 24 hours), the day's figures, the runs going on
  and the workflows. It refreshes itself (live indicator) and only links to the screens: nothing is done
  from it.
- Experimental: a workflow reads in batches what an inbound product (Tollbooth) received on a source
  marked `pull: true`, through switchyard-contracts 1.4's `ReceptionFeedInterface`.
  `Fluxx\Switchyard\Inbound\InboundReceptions::read()` builds the reading step (one record per reception,
  oldest first, held for the run), `open()` streams a reception's content and `reject()` fails one at once.
  The run's end settles the others: handled, failed with the run's error, or given back when cancelled.
- A step error that implements switchyard-contracts' `CategorizedFailure` (1.1), or wraps one, is classified
  by it: business when `isBusinessFailure()` says so, technical otherwise, before the
  `business_exception_classes` list. A partner call that Signalbox reports as refused (an invalid email
  address) is no longer retried; a timeout still is.
- While a step runs, Fluxx tells the Switchyard products that it is the cause of what they record: a
  `CurrentCauseProviderInterface` (switchyard-contracts) answers `fluxx:step:{runId}/{stepCode}`, and the
  reference resolver links those references to the step run page. Signalbox links each outbound call to the
  step that made it. A run started from inside a step now records that step as its cause.
- With sevj/switchyard-contracts 1.0 installed, Fluxx tells an alerting product (Flagman) when a run ends
  failed or partially failed: a `SignalEvent` of type `fluxx.run.failed` or `fluxx.run.partially_failed`,
  dispatched on the host's event dispatcher once the run is saved, about the workflow (one alert per
  workflow that keeps failing) with the run in its message and attributes. Its alert types, with the
  workflows to filter on, are listed for the rule editor (tag `switchyard.alert_type_provider`). Nobody
  listens when no alerting product is installed.
- A run started while another Switchyard product serves outside work records it as its cause: an API call
  served by Tollbooth that starts a workflow is shown as "Started by" on the run, with a link to the call
  (switchyard-contracts 0.2's CurrentCauseProviderInterface; a cause the caller gives, as Headway does,
  is kept).
- Fluxx tells the other products which runs one of their objects started (CausedObjectsProviderInterface),
  so Tollbooth's call detail links to the runs the call started.
- `fluxx:user:migrate` copies every Fluxx user into the suite's users at once (users the suite already
  knows are left as they are).
- Fluxx on the Switchyard suite pages (`/switchyard`), with switchyard-kit's suite-pages providers:
  - its card on the home page shows the runs of the day, the failed ones (in red when there are some)
    and the active runs, then the latest three failures of the past week, each linked to its run;
  - the suite's recent activity lists the runs of the past week that failed, partially failed, completed
    with warnings or were cancelled, and the relaunches, with who did it when Fluxx knows (the operator,
    else the trigger: `cron`, `api`, `ui`, `cli`);
  - the suite search (Ctrl K) finds workflows by name or code and runs by id prefix or batch reference;
  - the suite's health page shows Fluxx's system health checks.

  Each needs `FLUXX_VIEW`, and each is registered only when the installed switchyard-kit has its
  interface.
- With [switchyard-contracts](https://github.com/sevj/switchyard-contracts) installed, a Switchyard
  scheduler such as Headway can run Fluxx's maintenance tasks (self-heal every 5 minutes, run and payload
  pruning, daily recap, Observer push when configured) and start any workflow on a schedule: such runs
  have the `headway` trigger, keep what started them in their metadata, and their page shows it with a
  link back. Fluxx also resolves `fluxx:run` and `fluxx:workflow` references for the other products.

### Changed
- Dates are written and read in UTC whatever PHP's time zone: the entities' date columns use switchyard-kit's
  `utc_datetime_immutable` type (the same SQL column as `datetime_immutable`, so no schema change), and every
  query that compares dates binds them in UTC. Dates read back are `DateTimeImmutable` in UTC; Twig's `date`
  filter shows them in the application's zone. Rows written before by an application whose PHP time zone was not
  UTC stay in that zone: they read a few hours off (the offset of that zone). Applications in UTC see no change.
- Fluxx's block of the suite's general page keeps only its own facts (its migrations): PHP, Symfony, the
  environment, OPcache, the database size, the cache, the logs and the disk are shown once for every product in
  the suite's block (switchyard-kit `feature/overview`).
- The System health page is gone, and so is its menu item: Fluxx's health is its block of the Switchyard
  suite's general page (`/switchyard#fluxx`, switchyard-kit's `ProductHealthDetailsProviderInterface`), where
  `/health` leads with a 301. The block shows the checks, the findings as checks of their own (worth a look),
  the workers and the queue in its head, and the facts with how long reading them took; each check leads to
  the Runtime screen, which stays, with its actions. Its **System health** button and the home page's critical
  checks lead to the block.
- The Workflows, Runtime, Statistics and Configuration pages no longer carry a descriptive subtitle under
  their title, and System health keeps only its last refresh time. Detail pages keep the identifiers
  under their title.
- The category groups of the Workflows page are unfolded when the page opens. They still fold on a click.
- The pages that refresh themselves show the suite's live indicator (switchyard-ui `sy_live()`, needs
  switchyard-ui 1.4: raise the constraint at release), the same in every Switchyard product. Active runs
  and a run in progress follow every second; Runtime, the run list and a workflow's executions tab refresh
  every 5 s (they refreshed every 1 to 2 s). Each says when it last refreshed, and a failed refresh or a
  lost connection is said and retried after 5, 10, 20 then 30 s. The five scripts no longer keep their own
  timers, pause button and labels.
- A run another Switchyard product starts through the schedulable targets has that product as its trigger:
  `tollbooth` for a webhook, file or mail Tollbooth received, `headway` for a schedule as before. A cause
  whose product is not a short lower-case name keeps `headway`.
- The `fluxx_users` provider is the suite's provider (`switchyard_kit.user_provider`) under Fluxx's name, so
  a firewall written for Fluxx 1.x keeps working. It no longer copies a Fluxx 1.x user on their first
  sign-in: `fluxx:user:migrate` does it once for everyone.
- `fluxx:user:migrate` reads the `fluxx_user` table with SQL, says so when there is none, and with `--drop`
  drops it once its users are in the suite.
- Requires switchyard-kit 1.0 and switchyard-ui 1.0. Moving Fluxx 1.x users into the suite goes through
  the kit's `UserManager`; the asset route is imported from switchyard-ui (`type: switchyard_ui`).
- The login page is the Switchyard suite's, with Fluxx's mark; it still posts to `fluxx_login`, so hosts
  keep their firewall configuration.
- Fluxx's users are the Switchyard suite's (switchyard-kit's user management): one login, one user screen
  (`/switchyard/users`) and a My account page for every installed product. With `fluxx.security.enabled`
  (the default) Fluxx turns them on and keeps its `fluxx_users` provider, so the host's firewall
  configuration keeps working: the provider reads the suite's users and copies a Fluxx user into them on
  their first sign-in, password hash, display name and state included. A Fluxx admin (`ROLE_ADMIN`) becomes
  an admin of the suite, any other user a viewer of Fluxx.
- Fluxx's own user screens are removed: `/switchyard/fluxx/users/...` redirects to `/switchyard/users`. When
  Fluxx is the only Switchyard product and the host imports switchyard-kit's routes, its side menu links
  Users for suite admins; My account and Log out are in the side menu's foot (switchyard-kit 0.3.3 logs out
  through the firewall's own logout path, `fluxx_logout` included). With several products, both are in
  the suite bar.
- `fluxx:user:create` creates a user of the suite (a suite admin with `--admin`, else a viewer of Fluxx).
- The health page shows OPcache's state and the disk's free space in the page's language.
- Fluxx's mark keeps its shape, two inputs joining into one output, but is drawn with the Switchyard
  suite's colours: an accent Y. It replaces the cyan picture in the side menu, the suite's launcher and
  overview, the login page and the favicon (now `favicon.svg`, which follows the light or dark system
  theme).
- The back office is drawn inside the shell of [switchyard-kit](https://github.com/sevj/switchyard-kit),
  the Switchyard suite's shared back office: a side menu replaces the top navigation, and with another
  Switchyard product installed (Tollbooth) a suite bar with a product launcher appears above the pages.
  The theme (auto, light, dark) is shared with the other Switchyard back offices.
- Every screen is redrawn with [switchyard-ui](https://github.com/sevj/switchyard-ui)'s components (page
  heads, panels, figures, tables that turn into cards when narrow, filters, badges, live refresh
  indicator, confirmations), with the same information and actions as before: workflows, workflow detail
  and its tabs, run and step run detail, runs, active runs, statistics, runtime, health, configuration.
  The step graph, the run timeline, the run report and the payloads keep their Fluxx drawing in the
  suite's colours. Statuses use the suite's eight tones (a partial outcome is striped) and step types
  keep their colours as lower-case pills.
- Statistics stack each period's runs with and without errors in one bar instead of two side by side.
- The health page also lists its findings, which were computed but never shown.
- The runtime maintenance actions ask for confirmation. After relaunching or cancelling a run from the
  runs list, the list comes back on the same filters and page.
- Times written by the live pages (runtime, runs, active runs) follow the page's language instead of
  the browser's.
- The back office moves to the Switchyard suite's URLs: `/switchyard/fluxx/workflows/{code}/runs/{id}`
  instead of `/fluxx/workflow/{code}/run/{id}` (plural paths, under one prefix for the whole suite). The
  `/fluxx/...` addresses answer with a permanent redirect, query string included, so bookmarks and the
  links in sent recap emails keep working.
- `sevj/switchyard-kit` and `sevj/switchyard-ui` are now required.

- Screens and actions check three access levels through a voter instead of roles: `FLUXX_VIEW`
  (every screen), `FLUXX_OPERATE` (relaunch, cancel, rebuild a report) and `FLUXX_ADMIN` (runtime,
  health, users, configuration). They are granted by Fluxx's roles as before (`ROLE_FLUXX_USER` views,
  `ROLE_ADMIN` does everything) and by the Switchyard suite's: `ROLE_FLUXX_VIEWER`, `ROLE_FLUXX_OPERATOR`
  and `ROLE_SWITCHYARD_ADMIN` from switchyard-kit's user management. `ROLE_FLUXX_VIEWER` also implies
  `ROLE_FLUXX_USER`, so existing access rules let suite viewers in.
- The back office follows the language a Switchyard user chose (switchyard-ui's locale preference).
- Relaunching a whole run asks for confirmation, like cancelling it.

### Removed
- The `Fluxx\Entity\User` entity, its repository and its mapping: Fluxx persists nine tables, no longer
  `fluxx_user`, which the reference schema drops too.
- `fluxx:user:create`: create users with switchyard-kit's `switchyard:user:create`.
- Without switchyard-kit's bundle (a worker-only kernel), Fluxx registers no user provider.
- The old standalone layout (`standalone.html.twig`), the old login template, `theme.js` and the styles of
  the screens that no longer use Fluxx's markup (login, users, old headers, flashes and pagination).

### Fixed
- The routes import the README shows, `resource: '@FluxxBundle/config/routes.yaml'`, works: the bundle's path is
  the package's root, where `config/` is, no longer `src/`.
- In a Symfony 7.3+ application whose `config/routes.yaml` imports `routing.controllers` (the skeleton's
  default), Fluxx's screens stay under `/switchyard/fluxx`: that import no longer loads Fluxx's controllers a
  second time, without their prefix, at `/`.
- The application's workflows, step type providers and mappers are tagged by autoconfiguration
  (`fluxx.workflow`, `fluxx.step_type_provider`, `fluxx.mapper`), as the README said: the `_instanceof` rule
  an application added for them is no longer needed, and keeping it does no harm.
- The executions tab of a workflow no longer links the steps a run never reached (a cancelled or failed run,
  a run still going): those cards had no step run and their link answered 404. They are plain cards now.
- Running and started badges, running steps, critical swatches and anomaly marks use the suite's status
  amber (`--sy-amber`, switchyard-ui 1.2), so they stay amber whatever colours the user picks.
- The runtime page opened with its refresh paused now shows one snapshot instead of staying empty, and
  resuming the refresh while a request is running no longer stops it for good.
- The release-lock confirmation of the runtime page showed escaped characters instead of its text.

### Upgrade notes
- From Fluxx 1.x: register switchyard-ui and switchyard-kit (see 2.0.0), update, then run
  `bin/console switchyard:user:setup` and `bin/console fluxx:user:migrate --drop`. Until the migration
  runs, Fluxx 1.x users can't sign in. Fluxx admins become suite admins, the other users viewers of Fluxx.
- Requires `sevj/switchyard-kit` ^0.3.3.
- Import switchyard-kit's routes (`config/routes/switchyard.yaml`: `resource: .`, `type: switchyard`) to get
  the user screens and My account, and allow `^/switchyard/users` to `ROLE_SWITCHYARD_ADMIN` in
  `access_control` (see README, Security). Without the import, signing in keeps working but nobody can
  manage the users from the back office.
- Run `bin/console fluxx:user:migrate` once (or let users be copied as they sign in). It creates the suite's
  `switchyard_user` table when missing; `switchyard:user:setup --dump-sql` gives its SQL for a migration.
- The `fluxx_user` table and the `Fluxx\Entity\User` entity stay until 3.0, so a schema diff does not drop
  them before the users are copied. Drop the table yourself once every user signs in through the suite.
- Register `Switchyard\Ui\SwitchyardUiBundle` and `Switchyard\Kit\SwitchyardKitBundle` before
  `Fluxx\FluxxBundle` in `config/bundles.php` if Symfony Flex did not.
- Move the firewall and the access rules to the new prefix: firewall `pattern: ^/(switchyard|fluxx)` (the
  old prefix stays covered for the redirects), `^/switchyard/fluxx/login` public and `^/switchyard/fluxx`
  for `ROLE_FLUXX_USER`. Update `login_path` or `default_target_path` if they are paths rather than route
  names.
- A host that overrides Fluxx's templates (`templates/bundles/FluxxBundle/`) must redo its overrides: the
  layout extends switchyard-kit's shell and the pages' markup and CSS classes changed.
- Requires `sevj/switchyard-kit` ^0.3 and `sevj/switchyard-ui` ^0.1.4.

## [1.24.0] - 2026-11-28

### Changed
- Symfony 7.4 is the minimum: every Symfony requirement goes from `^7.3 || ^8.0` to `^7.4 || ^8.0`.
  Symfony 7.3 is no longer maintained; 7.4 is the long-term support release.
  Applications on Symfony 7.3 must upgrade to 7.4 before taking this version.
- The PHP requirement says PHP 8.4, which Fluxx already needed in practice: every DoctrineBundle version
  it accepts (3.2 and later) requires PHP 8.4, so `^8.3` could not be installed on PHP 8.3.
- The Composer licence is MIT, as the `LICENSE` file already said (`proprietary` was a leftover).
- The code follows the `@Symfony` coding style; nothing changes in behaviour.

### Added
- Development tools shared with the other Switchyard packages: PHPStan at level max, PHP-CS-Fixer and
  Deptrac, run by `composer qa` with the tests. Existing PHPStan findings are recorded in
  `phpstan-baseline.neon` and existing dependencies between namespaces in `deptrac.yaml`, so new code is
  held to the rules while the old findings are cleaned up over time.

### Fixed
- Fluxx could only boot on Symfony 8.1: the runtime snapshot provider asked for the Messenger serializer
  by an internal service id (`.signing.messenger.default_serializer`) that Symfony 8.1 creates and that
  Symfony 7.x and 8.2 do not, so the container failed to compile there. It now asks for the public
  `messenger.default_serializer`, which is the same serializer on 8.1 (signing included) and exists on
  every version. A new test boots Fluxx in a whole host kernel (Messenger, Doctrine, Security, Twig) to
  catch this kind of wiring error.
- The continuation priority test now reads its in-memory queues one message per fetch, like Redis, so it
  passes on Symfony 7.4 as on 8.x; the development requirements no longer accept PHPUnit 11, which lacks
  an API the tests use.

### Upgrade notes
- Upgrade Symfony to 7.4 or later if the application is still on 7.3.

## [1.23.3] - 2026-11-28

### Fixed
- Two batches of a loop storing the same payload content at the same moment, on two workers, failed with a
  unique violation on `uniq_fluxx_payload_content_run_hash`: neither saw the row the other had not committed
  yet. Shared content is now keyed by the step run that produced it, which stores it in one transaction; the
  branches of one step still share one content row.
- A step whose save failed at flush closed the worker's entity manager. Its loop then stayed `running`
  although the run had failed, and the worker died on its next write. The loop now fails with its run, and
  the worker reopens a closed entity manager once the message has failed.
- A loop step whose worker was killed mid-step (SIGKILL, out of memory) stayed `running` forever and held a
  batch slot, so the loop could stop opening batches. Self-healing now runs such a step again, as a retry,
  once no live worker has been on it for the stale lock timeout, even while other batches of the run go on.
- The active runs page, and the self-healing that finishes orphaned runs, loaded every finished batch of
  active loops (thousands of step runs, tens of MB per refresh). They now load the steps of the workflow
  graph and the unfinished batches only, and read the last activity of a run in SQL.
- The refresh indicator of a run page only showed during each request; it now shows while polling is on,
  as on the other pages.

## [1.23.2] - 2026-11-28

### Changed
- On the run page, the steps of a loop no longer list one row per batch: each inner step gets one row
  under its loop, adding up its batches, with the number of batches, the records processed, the average
  and longest duration per batch, the peak memory, and the batches failed or in progress. A run with
  hundreds of batches stays readable. Steps outside loops are listed as before.
- The statistics of a workflow list the inner steps of its loops too, per batch.

### Fixed
- Inner steps of loops were listed by code instead of name on the run page.
- A loop that failed showed no duration.

## [1.23.1] - 2026-11-28

### Fixed
- The active runs page, and the runtime page that polls it, failed with "Named parameter $loopRuns
  overwrites previous argument" as soon as a run was active (since 1.22.0).
- A loop whose idle driver found nothing left ran its inner steps once more on an empty batch, so every
  inner step had to cope with an input without records. That last request now opens no batch: the loop
  ends with the batch before it, and the run report and timeline leave the request out.

## [1.23.0] - 2026-11-28

### Added
- Loops that wait for work: the driver of a loop returns `LoopControl::idle($seconds)` when its source is
  empty for now but batches in flight may refill it. Its batch waits as `waiting` and the driver is asked
  again after `$seconds` with the same cursor. The loop ends once the driver still finds nothing while no
  other batch is in flight, at two checks in a row. Active runs show such a loop as *waiting for work*.
- Joins that forward records: `WorkflowStepDefinition::join(..., forwardRecords: true)` passes the records
  of its branches on to the step after it, merged in the order of the branches, inside a loop within each
  batch. Without the option a join still loads nothing and produces nothing.

## [1.22.1] - 2026-11-28

### Fixed
- An inner step of a loop that `reads` another inner step of the same loop read the output of the latest
  batch, not of its own: with several batches in flight, batch 1 could silently get the records of
  batch 2. It now reads the batch it runs for. Ancestors outside the loop are read as before.

## [1.22.0] - 2026-11-28

### Added
- Loops: `WorkflowStepDefinition::loop()` repeats inner steps batch by batch, driven by the cursor its
  first inner step returns with `LoopControl::next()` until `LoopControl::done()`. The rest of the
  workflow sees the loop as one step. Batches can be pipelined (`maxInFlight`) across workers, and an
  inner step can cap how many batches run it at once (`concurrency`, `1` for in order). A failed batch
  stops new batches, lets the ones in flight finish, then fails the loop; `maxIterations` bounds it.
  `pruneCompletedIterations` deletes the payloads of each batch once it completes.
- Polling steps: `WorkflowStepDefinition::poll()` asks again every `everySeconds` until the handler
  returns `PollOutcome::ready()`, for at most `timeoutSeconds`. A new `waiting` status, on the step run
  and on the run, tells an expected wait apart from a retry after an error.
- Relaunch from a batch: `fluxx:workflow:relaunch <run> --mode=step --step=<loop> --iteration=<n>`, and
  *Relaunch from batch N* on a failed batch of the run page. The batches before it are kept and batch N
  gets the cursor it had received, without any earlier payload. `fluxx:run:resume` picks a loop up again
  from its first incomplete batch.
- Operator UI: a loop is one card of the workflow graph, with a frame drawing its inner steps; active runs
  show the current batch, the batches done and the batches each inner step works on; the run timeline
  draws one lane per inner step with a bar per batch, and lists the batches with completed ones folded;
  the step run page shows one batch with `?iteration=N`. Waiting polling steps show their attempts, next
  attempt and message.
- Self-healing sends again a batch step whose message was lost, and a polling step whose next attempt is
  overdue, instead of finishing the run as an orphan.

### Changed
- The run report adds up the batches of a loop: objects and rejected records over all batches, the same
  anomaly raised by each batch once with its counts added up, and per inner step its total duration,
  volumes and number of batches (`loop`, `iterations` on each step of the report).
- Step statistics count every batch of an inner step; run totals no longer count the loop step run, which
  adds up its batches already.
- `WorkflowStepRunLookupInterface::findLatestByWorkflowRunAndStepName()`, `findCompletedByWorkflowRunAndStepNames()`
  and `WorkflowPayloadLookupInterface::findByWorkflowRunAndTargetStepNameOrdered()` take an optional
  iteration. These interfaces are internal; a host implementation must add the parameter.

### Upgrade notes
- Apply `migrations/upgrade-1.22.0-postgresql.sql` before deploying (see *Upgrading to 1.22* in the
  README). Run `assets:install` for the stylesheet.
- Messages queued by 1.21 still run: they carry no iteration, which only steps of loops need.
- A host that lists active statuses itself must add `waiting`, as `WorkflowRunStatus::isActive()` does.

## [1.21.5] - 2026-11-23

### Fixed
- A completed run could end without a report. The idle-worker watchdog loads the active runs into the
  worker's entity manager between two messages, and nothing cleared them: when that worker then
  received the report request, it got the run with the status it had at the check (`running`), refused
  it as not completed and built nothing. The watchdog now clears the entity manager after its check, so
  the next message, whatever it is, reads the stored state of the runs, steps and settings.
- A report the handler refuses to build is logged as an error, with the `fluxx:run:report` command to
  build it, instead of being dropped silently.
- The test suite runs in UTC whatever the PHP default timezone.

### Upgrade notes
- A run that completed without a report can be given one with *Rebuild the report* or
  `fluxx:run:report <run-id>`.
- On a worker that consumes the Fluxx transports, the entity manager is now cleared on an idle tick when
  the watchdog runs (at most once a minute). A host listener that keeps entities across idle ticks of
  such a worker must reload them.

## [1.21.4] - 2026-11-19

### Changed
- The run report keeps every anomaly line and every rejected record, instead of the first 20 lines of
  an anomaly and the first 100 rejected records of an object. Nothing a step reported is dropped any
  more: the step reports already stored all of it.
- Anomaly lines are listed largest count first, instead of in the order the step added them. A long
  list scrolls inside its block.

### Upgrade notes
- A report built before 1.21.4 still lacks the lines it dropped: rebuild it (*Rebuild the report*, or
  `fluxx:run:report <run-id>`) to list them all.
- Run `assets:install` for the stylesheet.

## [1.21.3] - 2026-11-18

### Fixed
- A run that has not started yet (`pending`, or `relaunched` and not picked up) is never considered
  abandoned, however long it waits in the queue. Under a backlog longer than the staleness window,
  `self-heal` and "release stale locks" released the locks of queued runs, a new run for the same key
  could take over a queued run's lock, and the orphan run finisher (self-heal and the idle-worker
  watchdog) failed queued runs.
- The orphan run finisher only looks at started runs (`running`, `retrying`), so queued runs no longer
  use up its limit of runs examined per pass.

### Upgrade notes
- A run whose first message was lost (Redis flushed without `fluxx:runtime:reset`) stays `pending`
  with its lock: cancel it, or release its lock with `fluxx:runtime:release-lock <run-id>`.

## [1.21.2] - 2026-11-18

### Fixed
- The runtime snapshot loads the owner runs of the active locks in one query instead of one per lock.
  With ~2,000 locks (a burst of webhooks) it took ~2.7 s of the ~3.2 s of each refresh of the runtime
  page, and of the system health.

## [1.21.1] - 2026-11-18

### Fixed
- A run started through `FluxxEngine::run()` stays `pending` until a worker runs its first step, instead
  of being marked `running` when it is queued. The active runs page, which lists the started runs only
  since 1.20.1, no longer shows every queued run, and a run's start time (and the duration reported to
  Fluxx Observer) no longer includes its wait in the queue. Synchronous runs are unchanged.

## [1.21.0] - 2026-11-18

### Upgrade notes
- Nothing to do to keep the current behaviour. To finish started runs first, declare the continuation
  transport, set `MESSENGER_TRANSPORT_FLUXX_CONTINUE_DSN`, enable
  `fluxx.runtime.continuation_transport_name` and consume it first (`messenger:consume fluxx_continue
  fluxx`), all in the same deploy.

### Added
- Continuation transport (`fluxx.runtime.continuation_transport_name`, DSN in
  `MESSENGER_TRANSPORT_FLUXX_CONTINUE_DSN`): the steps of runs that have already started (next steps,
  retries, deferrals, run reports) go to it, and workers consume it before the main transport, so a
  started run finishes before new runs begin. Off by default; see *Finishing started runs first* in
  `README.md`. Workflows do not change.
- `fluxx:runtime:inspect` lists each queue, and the system health reports a queue with messages that
  no worker reads.

### Changed
- `purge-dead-consumers`, `reclaim-pending`, `self-heal` and `fluxx:runtime:reset` cover every Fluxx
  transport. The runtime snapshot gains a `queues` list; `summary` holds the totals.
- A worker is recorded under `fluxx.runtime.transport_name` whichever Fluxx queue its message came
  from (the receiver name tells the queue).
- `StepMessageDispatcher::dispatch()` takes optional stamps.

## [1.20.1] - 2026-11-18

### Changed
- The active runs page only lists the runs a worker has started (`running` and `retrying`): runs still
  waiting for a worker (`pending`, or `relaunched` and not started yet) are left out.

## [1.20.0] - 2026-11-18

### Added
- Push to Fluxx Observer: `fluxx:observer:push` sends the system health and the reports of the runs
  changed since its previous push, and of every active run, to the observer set in the new
  `fluxx.observer` configuration (`url`, `token`, `timeout_seconds`). Only metadata is sent: no
  record, payload, error message or error context. See the *Fluxx Observer* section of `README.md`.

### Changed
- `symfony/http-client` is now required.

## [1.19.0] - 2026-11-17

### Upgrade notes
- Stop the workers and apply `migrations/upgrade-1.19.0-postgresql.sql` before deploying: the new
  columns are mapped.
- `WorkflowRunStatus::CompletedWithWarnings`, `WorkflowStepRunStatus::CompletedWithWarnings` and
  `WorkflowStepType::Check` are new enum cases: a host matching exhaustively on these enums must
  handle them.

### Added
- Run reports: a workflow declaring `report: new WorkflowReportConfiguration(...)` gets, for every run
  ending `completed` or `completed_with_warnings`, a stored report shown in a *Report* tab of the run
  page (objects, step durations and throughput, critical path, anomalies, checks, application
  sections). Steps describe what they did with `StepReport`, and associations with
  `StepReport::links()`, shown in their own *Links* block; the metadata keys `created`, `updated`,
  `excluded` and `rejected_records` are read for steps that don't. `fluxx:run:report` and a *Rebuild
  the report* button build it again. Requires `migrations/upgrade-1.19.0-postgresql.sql`.
- Check steps (`WorkflowStepType::Check`, `CheckStepInterface`, `CheckReport`): read-only controls whose
  deviations complete the step and the run with warnings, never fail them. A `CheckResult` can carry a
  `subject` and a `hint` shown in the report.
- `completed_with_warnings` status for steps and runs, a `warning_count` kept after payload pruning,
  and the runs with warnings in the daily recap.
- `fluxx:run:cancel` cancels an active run from the command line.

### Fixed
- A run whose branch failed while another one was still running could stay `running` until
  `fluxx:runtime:self-heal`: a worker finalizing the run read step runs it had loaded earlier, with
  their old status, and two workers finalizing at once could miss each other's commit. The
  finalization now locks the run row (PostgreSQL) and reads the run and its step runs again.
- A run whose payloads were pruned could still be cancelled.
- Relaunching a run that was itself a relaunch could fail with "could not find the output of its
  ancestor": a relaunched run only holds the outputs its own relaunched steps needed. A relaunch now
  takes the outputs of a preserved step from the run that actually executed it.

## [1.18.0] - 2026-11-17

### Added
- `transactional` option on `WorkflowStepDefinition`. `false` runs the handler outside any
  transaction, as 1.16.0 to 1.17.1 did for every step.
- `fluxx:run:resume` and the `resume` relaunch mode (`WorkflowRetryOperator::resumeRun()`): restart
  every step of a run that did not complete, from all its failed branches at once, and keep every
  completed step whatever its branch. A step relaunch keeps only the ancestors of its restart step, so a
  join or a step reading a sibling branch could not run in it.

### Fixed
- **Restores a behaviour broken in 1.16.0:** a step handler runs in a transaction again by default,
  so what it wrote is rolled back when it fails. Hosts relying on this rollback lost data on failure
  since 1.16.0, and a step that needs no such transaction now has to opt out.
- What a failed handler persisted without flushing is no longer written with the failure of its step.

## [1.17.1] - 2026-11-04

### Changed
- The runs table is compact: the run id is shortened to 8 characters, the workflow cell also holds
  the category, a new flow column holds the source, the target and the trigger, and a new timing
  column holds the creation date and the duration. Full run ids, dates and errors show on hover.
- Between 900 and 1180 pixels wide, the runs table scrolls horizontally instead of clipping its
  actions.

### Fixed
- Chips of the runs table no longer break in the middle of a word.
- The bottom border of the run cell lines up with the rest of its row, on the runs table and on the
  executions tab.

## [1.17.0] - 2026-11-04

### Added
- The global statistics page can be filtered by workflow. The filter and the period are kept when
  the other one changes.

### Changed
- **Behaviour change:** average and P95 durations only cover `completed` and `partially_failed`
  runs. A failed run ends when it gets cleaned up, sometimes days later, which made these figures
  meaningless.
- **Behaviour change:** rejected records no longer include failed steps, which each recorded one
  error for their own failure. Handled minus succeeded now equals rejected.
- Record totals are labelled as handled per step, since a record going through several steps
  counts once per step.
- Periods are named after what they cover: last 7 days, last 30 days and last 12 months.
- Durations and large counts are easier to read, and chart labels and tooltips follow the locale.
- The global page and the workflow tab share the same statistics code and chart.

### Fixed
- The period selector no longer disappears when the selected period has no run.
- Chart ticks and gridlines line up with the bars, a day without any run draws nothing, and the
  chart no longer wraps on small screens.

## [1.16.0] - 2026-11-04

### Upgrade
- The `fluxx_workflow_execution_lock` table gets an `active_lock_key` column with a unique index.
  Apply `migrations/upgrade-1.16.0-postgresql.sql` before deploying (see the README for other
  databases).

### Added
- The run page shows the launch parameters of the run, and refreshes on its own while the run is
  active.
- The run page links to the runs started by relaunching it, on top of the existing link back to
  the original run.

### Changed
- Declare `symfony/mailer`, `symfony/security-csrf` and `ext-redis` as dependencies: the bundle
  uses them without requiring them, which could break the installation in a host application.
- The live polling controls sit at the right of the page header on every page. On a workflow
  page they only show on the executions tab, which is the only one they refresh.
- The runs page has a single filter form: searching no longer drops the filters, and applying
  filters no longer drops the search. The count sits above the table and follows the live refresh.
- **Behaviour change:** a step handler no longer runs inside the transaction of the runtime, which
  now only covers saving the outcome of the step. Long API calls no longer keep a transaction open.
  What a handler writes to the database is kept when it fails afterwards: a handler that relied on
  that rollback must open its own transaction. A connection lost during the handler is reopened
  before the outcome is saved.

### Removed
- The troubleshooting page: the runs page lists the same failures, with more filters. The
  `fluxx_troubleshooting_index` route no longer exists, so `/fluxx/troubleshooting` answers 404.

### Fixed
- Table rows stay clickable after a live refresh, and on the run page where they never were.
- A run that is alive no longer loses its execution lock to a second launch, or to the release
  of stale locks, while its next step waits in the queue. A lock is only recovered once its run
  has been inactive for the stale timeout, so a new launch is refused until then after a worker
  crash, unless the run has been finalized as orphaned in the meantime.
- Two simultaneous launches can no longer both acquire the same lock: the database refuses the
  second one, which ends in the usual lock conflict.
- A step recorded as failed is no longer executed again when Messenger redelivers its message
  while a sibling branch is still running. Final step failures are now rejected without retry,
  and go straight to the failure transport when there is one.
- Relaunch and cancel actions are only shown to `ROLE_ADMIN` users, instead of ending in a 403
  for the others. The actions column is hidden from them too.
- The form that relaunches a step is hidden while it would be refused: when the run is still
  active or its payloads have been pruned.
- Operation messages are translated instead of being always displayed in English, and the `lang`
  attribute of the page follows the request locale.
- The version of the bundle assets is computed from their content, so that browsers cannot keep
  a stale stylesheet or script after an upgrade.

## [1.15.3] - 2026-11-03

### Changed
- The steps table of a run lists the steps in execution order with their start time, so the
  numbering reflects what the workers actually did.

### Fixed
- Long step codes in the run timeline are truncated with an ellipsis instead of wrapping
  under the bars, and the duration written beside a narrow bar no longer overlaps it.
- The `#` column header of the run steps table showed its translation key in English.

## [1.15.2] - 2026-11-03

### Changed
- The run timeline places each step on its real start time and lists the steps in
  chronological order, indented by their depth in the dependency graph, so parallel
  branches show up as neighbouring rows. Durations of narrow bars are written next to the
  bar instead of being clipped inside it, and zero-length steps stay visible.

## [1.15.1] - 2026-11-03

### Changed
- Step durations are displayed in seconds with one decimal above a second, then in minutes
  and hours, on the run page, the executions tab, the timeline, the statistics and the
  runtime dashboard. Templates can use the `fluxx_duration` Twig filter.

## [1.15.0] - 2026-11-03

### Changed
- New back office design: flat surfaces, monospace labels, one accent colour and bracketed
  text buttons. Pages now extend a shared `base.html.twig` layout, and the five theme variants
  are replaced by a dark and a light theme switched from the top bar and remembered in the
  browser.

## [1.14.0] - 2026-11-03

### Added
- Ancestor reads: a step declaring `reads` on `WorkflowStepDefinition` can load the output of
  any of its ancestors with `WorkflowStepInput::recordsFromAncestor()`. Definitions are
  validated when built, and relaunches keep the outputs read from preserved ancestors.
- `join` step type and `WorkflowStepDefinition::join()`: a virtual step that only joins
  branches, loading no input and producing no records.

### Changed
- The workflow conventions now describe join steps instead of guards.

## [1.13.1] - 2026-11-03

### Added
- The runtime dashboard shows the live progress of the step each worker is processing.

### Fixed
- The active runs page loads the stylesheet that styles step progress, instead of a version
  still cached by the browser.

## [1.13.0] - 2026-11-03

### Added
- Live step progress: step handlers can publish their advancement through the new
  `StepProgressReporterInterface`, and the active runs page shows it for each running step.
  Progress is kept in the Redis instance of the fluxx transport, outside of the step's
  database transaction, and a reporting failure never fails the step.

### Fixed
- The login page shows the actual authentication error from the security component instead
  of always showing a generic invalid credentials message.

### Documentation
- Document the workflow conventions: start with a single step, end with a single step, and
  use guards, virtual steps that only join branches, when needed.

## [1.12.2] - 2026-10-30

### Fixed
- Require `doctrine/orm` `^3.7`: the repositories pass `SortDirection` instances to
  `QueryBuilder::orderBy()`, which older 3.x releases reject with a `TypeError`.

## [1.12.1] - 2026-10-30

### Fixed
- Declare `symfony/polyfill-php86` as a dependency: repositories use the PHP 8.6
  `SortDirection` enum, which failed with `Attempted to load class "SortDirection"`
  in host applications that did not already have the polyfill installed.

## [1.12.0] - 2026-10-22

### Added
- Deferred steps: a step that throws an exception implementing the new
  `Fluxx\Workflow\Error\WorkflowDeferralInterface` (ready-made implementation:
  `DeferredWorkflowException`) is not counted as a failure. Its step run goes to
  `retrying` and is re-dispatched with a delay up to `deferredUntil()`, without
  consuming the retry budget (`retryCount` and `maxGlobalRetries` are untouched),
  so it can wait as long as needed, for instance while an upstream API rate-limits
  the application. Other errors keep their current retry and failure behaviour.
  The step run metadata records a `deferral` entry (count, last deferred date,
  next retry date).

### Changed
- A run with a retry scheduled in the future is no longer finalized by the
  orphan run finisher, and its execution lock is no longer recovered as stale,
  so long deferrals do not turn into interrupted runs or duplicate runs.

## [1.11.0] - 2026-10-22

### Added
- Runtime dashboard: the rate limiters table has a "Resets in" column showing the
  time left before each fixed-window limiter renews its budget, with the exact
  renewal date below. The snapshot exposes it as `resetAt` and `resetMs`, read
  from the limiter's stored window, and both are `null` when the window is unused
  or the policy has no single renewal moment (sliding window, token bucket).
  Compound limiters remain ignored. The new `runtime_index.rate_limiter_reset`
  translation key is provided in English and French.

## [1.10.10] - 2026-10-21

### Changed
- Runtime dashboard: the active locks and live messages tables render only the
  first 10 rows of each snapshot. A "Load %count% more ..." button is appended
  after the visible rows and reveals the next batch of 10 on every click, so a
  large backlog no longer forces the browser to rebuild hundreds of table rows
  on every one-second polling refresh. The visible choice survives re-renders
  and the summary counters keep reporting the real totals. Buttons and labels
  go through the `runtime_index.load_more_locks` / `runtime_index.load_more_messages`
  translation keys.

## [1.10.9] - 2026-10-20

### Fixed
- Step failures no longer leave runs stuck in `running` when the failure itself
  comes from the Doctrine layer. When an error occurs during `flush()`/`commit()`
  (unique constraint violation, lost connection, recompiled DI container under a
  live worker), Doctrine permanently closes the entity manager, so the previous
  error-recording path (`markFailed` + finalize + flush inside `handleStepError`)
  could no longer persist anything: the step kept its `running` status with no
  error message, the run kept its `running` status and held its execution lock
  forever, and Messenger's `max_retries: 0` configuration dropped the message.
  `handleStepError` now wraps `beginTransaction()` inside the try (a closed
  manager no longer escapes unrecorded), guards `rollbackIfActive()` with a
  connection-level `rollBack()` fallback, and on bookkeeping failure persists
  the definitive failure state via raw `UPDATE` statements issued directly on
  the DBAL connection (step run marked `failed` with error message and
  durations when known, run marked `failed` or `partially_failed` depending on
  whether other step runs completed, `finished_at` stamped, execution lock
  released). Messenger still sees the original exception and drops the
  message; the run is never resumable-via-message but its persisted state is
  now consistent and relaunchable from the UI or `fluxx:workflow:relaunch`.

## [1.10.8] - 2026-10-20

### Added
- Active runs live view: each active run card shows the execution lock key the
  run holds as a lock chip in its meta row (tooltip "Locked: %key%"). The key
  is only shown when the workflow actually read it from the database, i.e. when
  the run acquired an execution lock.

## [1.10.7] - 2026-10-20

### Fixed
- Repository queries passed the sort direction as a string (`'ASC'`/`'DESC'`) to
  `Doctrine\ORM\QueryBuilder::orderBy()`/`addOrderBy()`, emitting a
  `doctrine/orm` deprecation on every query build
  (https://github.com/doctrine/orm/issues/11313). All 24 call sites in
  `src/Repository/` now pass `SortDirection::Ascending`/`SortDirection::Descending`
  instances; the enum is provided transitively by `doctrine/orm` via
  `symfony/polyfill-php86` (native since PHP 8.6).

## [1.10.6] - 2026-10-19

### Added
- Runtime dashboard: new "Rate limiters" panel. Every `limiter.*` service
  registered by the host application (tag `rate_limiter`) is listed with its
  remaining tokens, usage bar and next availability. Limiters are peeked with
  `consume(0)` and therefore unkeyed: host applications must consume limiters
  without a custom key (or accept that per-key budgets stay invisible).
  Compound limiters are omitted: they hold no state of their own, the limiter
  rows of their children already carry the full picture.

### Fixed
- `WorkflowRun::stepRuns` ordered its collection with string directions in
  `#[ORM\OrderBy]`, which emits a `doctrine/orm` deprecation on every metadata
  load (`Using "ASC" as an order by direction is deprecated in favor of passing
  a SortDirection instance`). The mapping now passes `SortDirection::Ascending`
  instances; the enum is provided transitively by `doctrine/orm` via
  `symfony/polyfill-php86`.
- Workflow graph on the run detail page: lanes for parallel fan-outs were
  emitted in an arbitrary order (array spaceship comparison puts shorter
  paths first), the fan-in collision resolver demoted wide split parents to a
  single random free lane, and single-lane columns were re-spread evenly
  across the full graph height, detaching children from their parent's lane
  window. Concretely, wide workflows (e.g. many parallel Battle.net sync
  branches feeding a merge) rendered with the parent block parked at a
  pseudo-random row and long edges criss-crossing the picture. Terminal lanes
  now follow the definition's reading order, spanners keep their lane window
  (shifted only on a real conflict, demoted as a last resort), and children
  stay nested inside their parent's span. Edges entering a merge node anchor
  at the source's own lane so fan-ins render as a straight horizontal bus
  instead of S-curves sweeping through unrelated cards.

## [1.10.5] - 2026-10-15

### Removed
- Dropped the redundant "Active runs" subtitle ("What the application is
  executing right now. The view refreshes automatically.") below the page
  heading; the `runs_active.subtitle` translation key was removed.

## [1.10.4] - 2026-10-15

### Fixed
- The runtime dashboard self-healing panel action "Release stale locks" failed
  with `Unknown self-healing action "release_stale_locks"`: the form posted the
  action, but `RuntimeSelfHealController` had no matching `match` arm, so
  `StaleLockReleaser` was never invoked from the UI. The action is now wired and
  reports the number of released locks.

## [1.10.3] - 2026-10-15

### Changed
- The "Latest activity" feed of the "Active runs" live view gets a scrollable
  fixed-height container so long feeds no longer stretch the page.

## [1.10.2] - 2026-10-15

### Changed
- The "Active runs" live view lists the most recently started runs first instead
  of oldest first.

## [1.10.1] - 2026-10-15

### Fixed
- Orphan-run self-healing now also covers synchronous (in-process) runs: they
  were previously excluded, yet production data showed they are the primary
  source of eternal runs (CLI/host process killed mid-run). Synchronous runs are
  finalized on step-activity staleness alone, as they have no worker claim to
  check. The live view flags stalled synchronous runs the same way.

## [1.10.0] - 2026-10-15

### Added
- Self-healing for orphaned runs. A run whose worker died (crash, OOM, container
  loss) used to stay `running`/`retrying`/`pending` forever:
  - `Fluxx\Operations\OrphanRunFinisher` finalizes runs with no live claim from a
    processing worker and no recorded activity within the stale-lock window as
    `failed`, marks their unfinished step runs failed with the same message, and
    releases their execution lock. Synchronous (in-process) runs are excluded.
  - `Fluxx\Runtime\WorkerState\OrphanRunWatchdog` listens to worker idle ticks
    (fluxx transport only) and invokes the finisher at most every 60 seconds,
    using the `stale_lock_timeout_seconds` setting as the staleness window.
    Healing is now automatic: any live worker closes orphaned runs within a
    minute, with no operator action.
- `fluxx:runtime:self-heal` gains `--orphan-threshold` (0 = setting value) and
  `--skip-orphans`, and now finishes orphaned runs as its final step.
- Runtime dashboard self-healing panel and `RuntimeSelfHealController` gain a
  "Close orphaned runs" action (admin).
- The "Active runs" live view flags suspected orphaned runs (no worker claim and
  no activity within the staleness window) with an explanatory badge.
- `RuntimeWorkerStateRepository::findProcessingRunIds` distinguishes workers
  claiming a run between two dispatched steps from mid-step processing where no
  heartbeat is emitted.

### Fixed
- `FluxxRuntime` no longer recomputes a run status when it reached a terminal
  state between the step dispatch and the completion check, preventing a
  watchdog-or operator-finalized run from being resurrected (`completed`,
  `running` or `retaining`) by a step that was still executing.

## [1.9.0] - 2026-10-15

### Added
- "Active runs" live view (`/fluxx/runs/active`, nav link "Active runs") focused on what the
  application is executing right now, as an operational complement to the runs catalog
  (history) and the runtime dashboard (queues and workers, admin-only):
  - one card per in-progress run (`pending`, `relaunched`, `retrying`, `running`, oldest first,
    capped at 50) showing source/target systems, trigger, status badge, elapsed time, and the
    workers currently processing it;
  - the steps currently executing per run (`running`/`relaunched` steps without a finish time,
    with elapsed time and step-type tone) and a progress bar with completed/failed steps over
    the workflow's total step count;
  - a "Latest activity" feed listing step runs recorded or updated within the last 15 minutes
    (queued, running, completed, failed, retrying) with links to the run detail;
  - summary counters (active runs, steps executing, busy workers) refreshed every second by a
    fragment polling endpoint (`/fluxx/runs/active/poll`), with the same pause/resume and
    offline/error indicators as the runs catalog.
- `WorkflowRunRepository::findActiveRuns` and
  `WorkflowStepRunRepository::findRecentActivity` repository queries backing the view.
- `Fluxx\Ui\ActiveRunBoard`, `ActiveRunsViewFactory` and their read-only view objects
  (`ActiveRunBoardPage`, `ActiveRunRowView`, `ActiveRunStepView`, `ActiveRunActivityView`).
- Unit tests for the progress/current-step/activity window rules.

## [1.7.2] - 2026-10-12

### Added
- `SynchronousFluxxEngineInterface::runWithResult` now accepts an optional
  `?OutputInterface $output` parameter. When supplied (the
  `fluxx:workflow:run --sync` command now passes its console output through),
  the synchronous engine prints one progress line per executed step during the
  breadth-first traversal:

      Step 1/27: Fetch company list (efficy_company_list_fetch)… 3644 processed, 1.20s
      Step 3/27: Write companies to HubSpot (hubspot_company_write)… 3644 processed, 3 errors, 45.00s
      Step 4/27: Barrier (efficy_base_entities_barrier)… done, 0.00s

  The "name (code)…" prefix is written before the step starts so long-running
  steps are visible immediately; the `+N processed, errorCount, duration`
  suffix is appended once the step returns. When a step throws, the line is
  completed with ` FAILED: <message>` and the exception propagates as before.
  The parameter is optional and defaults to `null`, so existing callers and
  mock consumers are unaffected.

## [1.7.1] - 2026-10-12

### Fixed
- Workflow graph layout now correctly handles DAGs with more than two parallel
  branches joining into a merge step. Previously, `rowCount` was computed from
  terminal lane paths only, causing nodes assigned to lanes beyond that count
  to overflow the grid and edges to be clipped by the SVG viewBox.
- `resolveLaneSpans`: widens root and merge steps to span all occupied lanes
  after `resolveFanInLaneCollisions` assigns single-lane nodes to higher lanes.
  Propagates multi-lane spans to only-child descendants.
- `centerColumnLanes`: vertically centers each column's single-lane nodes so
  every level's centroid aligns with the graph center, regardless of how many
  items share that level.
- `computeMaxLane`: extracted helper to determine the true row count after
  collision resolution.

## [1.7.0] - 2026-10-09

### Added
- `SynchronousFluxxEngineInterface` so callers can type-hint the synchronous engine
  without depending on the concrete `SynchronousFluxxEngine` class. Both classes
  keep implementing `FluxxEngineInterface`.
- `RunWorkflowCommand::--sync` option: when set, the command executes the workflow
  synchronously (`SynchronousFluxxEngine::runWithResult`) and prints the resulting
  records. Default behavior (async dispatch) is unchanged.
- `RunWorkflowCommand` test covering synchronous execution output.

## [1.6.1] - 2026-09-30

### Changed
- Some ui fixes

## [1.6.0] - 2026-09-30

### Added
- Swimlane timeline on the run detail page, plotted above the per-step table.
- `RunTimeline` service + `RunTimelineView`/`RunTimelineStepView` view models computing
  proportional step windows in PHP; `RunTimelineTest` covers the cases.
- `run_show.timeline_*` translations (en/fr).

### Changed
- `RunDetailView` carries a precomputed `timeline`; `RunDetails` builds it via `RunTimeline`.
- `run_show` stylesheet cache-bust bumped to `20260930-timeline`.

### Removed
- Orphan `SettingsController` + `templates/settings/`; `GET /fluxx/settings` permanently
  redirects to `/fluxx/configuration?tab=daily_recap`. Orphan `settings.title/heading/subtitle`
  translation keys dropped.
- Internal `docs/` working notes and screenshots.

## [1.5.1] - 2026-09-28

### Added
- Persist and surface the synchronous execution mode on `WorkflowRun`: a
  `synchronous` flag set by `SynchronousFluxxEngine`, and a badge shown in the
  runs list, executions tab, and run detail.

## [1.5.0] - 2026-09-28

### Added
- `SynchronousFluxxEngine`, a synchronous variant of `FluxxEngine` that executes the
  entire step graph in the calling process (no Messenger). Implements
  `FluxxEngineInterface` (`run()` returns the `runId`) and exposes `runWithResult()`
  which returns a `SynchronousWorkflowResult` carrying both the `runId` and the
  records produced by the terminal (leaf) step.
- `SynchronousWorkflowResult`, a value object holding `runId` + `records`.
- `FluxxRuntime::lastResult(): ?WorkflowStepResult` exposing the `WorkflowStepResult`
  of the last step executed on the happy path.
- Documentation of the synchronous variant in `docs/fluxx.md` (section 4.1).
- Unit tests `SynchronousFluxxEngineTest` covering single/multi-step execution,
  leaf record capture (list and associative dict), `runId` return, and failure
  handling (run marked `Failed`, lock released, exception rethrown).

### Changed
- `FluxxRuntime` is no longer `readonly` (added a mutable `lastResult` property).
  No public signature change; existing properties remain `private` with no setters.

## [1.4.0] - 2026-09-21

### Added
- `CHANGELOG.md` tracking notable changes for each release.
- Versioning & breaking-change policy documented in `README.md`, including the explicit definition of
  the public API (`WorkflowInterface`, `WorkflowStepDefinition`, the `Workflow\Step` interfaces, and the
  `WorkflowRunStatus` / `WorkflowStepType` enums).
- Internal `Fluxx\Reporting\WorkflowStepRunStatistics` service exposing the step-run statistics and
  reporting read models previously owned by `WorkflowStepRunRepository`.

### Changed
- Extracted step-run statistics and reporting read models out of `WorkflowStepRunRepository` into the
  dedicated `Fluxx\Reporting\WorkflowStepRunStatistics` service. `WorkflowStepRunRepository` now only
  exposes entity-lookup queries, and `GlobalStatistics`, `WorkflowDetails`, `DailyWorkflowRecapBuilder`
  and `FluxxRuntimeSnapshotProvider` depend on the new reporting service instead of the repository.

  Internal refactor: no public API change. Method signatures that fed the views (for example
  `aggregateLatestStepStatisticsSinceAll()`, `aggregateLatestStepStatisticsByWorkflowNameSince()`,
  `summarizeByWorkflowRuns()`, `findLatestByWorkflowRunsAndStepNamesIndexed()` and
  `findErroredStepRowsByWorkflowRunsGrouped()`) keep the same behaviour; they moved from the repository
  to `WorkflowStepRunStatistics`.

### Fixed
- Test suite no longer emits PHPUnit 13 deprecations or "no expectations configured" notices.
  Mocks that only stub collaborators now use `createStub()` (or `#[AllowMockObjectsWithoutExpectations]`
  on test classes that share mocked collaborators across assertions), while mocks that verify calls keep
  `createMock()` + `expects()`.

## [1.3.2] - 2026-09-21

### Added
- Step-run pruning commands and a `prune` capability for the runtime.
- French translations.

### Changed
- Runtime views styling/CSS polish.

## [1.3.1] - 2026-09-21

### Added
- Chunked processing of workflow steps to bound memory usage on large runs.

### Changed
- Runtime view updates.

## [1.2.2] - 2026-09-17

### Fixed
- Missing repository method that prevented the troubleshooting view from loading.

## [1.2.1] - 2026-09-14

### Added
- First unit tests covering repositories and runtime views (`tests/` namespace bootstrapped).
