# Configuration reference

What an application configures for Fluxx: the `fluxx:` keys, environment variables, and the wiring in Messenger, Doctrine, routing and security. `bin/console config:dump-reference fluxx` prints the tree of the installed version, with these descriptions.

## `fluxx:` keys

```yaml
# config/packages/fluxx.yaml: every key is optional
fluxx:
    entity_manager: ~             # the Doctrine entity manager that maps Fluxx's entities, and so the connection of its tables; null: the default one
    table_prefix: fluxx_          # prefix of Fluxx's tables, their indexes and unique constraints

    security:
        enabled: true             # Fluxx turns on the Switchyard suite's users (switchyard-kit) and declares the "fluxx_users" provider; false when the application authenticates users itself

    runtime:
        transport_name: fluxx                 # the Messenger transport of the steps; must match framework.messenger.transports
        continuation_transport_name: ~        # optional transport for the steps of runs already started, read first (DSN: MESSENGER_TRANSPORT_FLUXX_CONTINUE_DSN)
        defaults:                             # defaults; operators can change them on the configuration page
            stale_lock_timeout_seconds: 1800          # a lock of a run inactive this long can be recovered
            worker_heartbeat_timeout_seconds: 120     # a worker silent this long shows as idle or offline
            health_warning_threshold_seconds: 60
            health_critical_threshold_seconds: 300
            max_global_retries: 10                    # cap on every retry policy, per step; 0 disables retries
            max_payload_records: 1000                 # records per stored chunk between two steps; 0: one row whatever the size

    error_classification:
        enabled: true                         # untagged exceptions of these classes count as business errors (never retried)
        business_exception_classes:
            - InvalidArgumentException
            - LogicException
            - DomainException
            - OutOfBoundsException

    observer:                                 # push health and run reports to a Fluxx Observer; disabled while url or token is empty
        url: ''
        token: ''
        timeout_seconds: 10
```

The daily recap (recipients, sender) and the runtime defaults are also editable on Fluxx's configuration page, stored in the `fluxx_setting` table; the YAML values are the defaults.

## Environment variables

| Variable | Needed | Holds |
| --- | --- | --- |
| `MESSENGER_TRANSPORT_FLUXX_DSN` | always | the Redis DSN of the Fluxx transport, `redis://host:6379/<stream>/<group>/<consumer>`. Fluxx reads it itself (runtime page, self-heal), so define it even when the transport is declared another way. One consumer name per worker process. |
| `MESSENGER_TRANSPORT_FLUXX_CONTINUE_DSN` | with `continuation_transport_name` | the continuation transport's DSN: same Redis, its own stream, the same consumer name as the worker's main DSN |
| `DATABASE_URL` | always | Doctrine's connection (any platform Doctrine supports; PostgreSQL is the reference) |

## Messenger

```yaml
framework:
    messenger:
        transports:
            fluxx:
                dsn: '%env(MESSENGER_TRANSPORT_FLUXX_DSN)%'
                retry_strategy: { max_retries: 3, multiplier: 2 }   # only for messages whose handling crashed before the step was recorded
        routing:
            Fluxx\Workflow\Message\RunWorkflowStepMessage: fluxx
            Fluxx\Workflow\Message\BuildRunReportMessage: fluxx
```

An unrouted message is handled synchronously, inside whatever dispatched it.

## Doctrine

Fluxx needs DoctrineBundle with the ORM. It registers its own entity mapping and the `utc_datetime_immutable` type; nothing to declare. Create and update its tables with `bin/console switchyard:setup` (every installed Switchyard product) or `bin/console fluxx:setup`; `--dump-sql` prints the SQL for a migration. Both read Fluxx's entities, never drop a table and never touch the application's tables. If the application uses `doctrine:schema:update` or Doctrine Migrations' diff on the same entity manager, they see Fluxx's tables too: that is expected.

## Services

The application's workflows (`WorkflowInterface`), step type providers (`StepTypeProviderInterface`) and mappers (`MapperInterface`) are tagged by autoconfiguration (`fluxx.workflow`, `fluxx.step_type_provider`, `fluxx.mapper`): the default `config/services.yaml` of a Flex application is enough. Fluxx 2.7 and older needed an `_instanceof` rule in the application's `services.yaml`.

Autowirable services an application uses:

- `Fluxx\Workflow\FluxxEngineInterface`: start a run.
- `Fluxx\Workflow\SynchronousFluxxEngineInterface`: run one in the current process.
- `Fluxx\Workflow\Progress\StepProgressReporterInterface`: report a step's progress.
- `Fluxx\Switchyard\Inbound\InboundReceptions`: read Tollbooth receptions, with Tollbooth installed.

## Routes

```yaml
# config/routes/fluxx.yaml
fluxx:
    resource: '@FluxxBundle/config/routes.yaml'
```

Fluxx 2.7 and older: import `'../../vendor/sevj/fluxx/config/routes.yaml'` instead (the bundle's path was its `src/` directory), and replace a `routing.controllers` import in `config/routes.yaml` by the application's controller directory (it loaded Fluxx's controllers again without their prefix). The screens live under `/switchyard/fluxx`. The suite's own pages (login, users, my account) come from switchyard-kit's routes: see the `switchyard` skill.

## Security

Fluxx registers no firewall and no `access_control`: the application protects `/switchyard`. With `fluxx.security.enabled: true` (default), users are the Switchyard suite's (switchyard-kit, provider `switchyard_users`; `fluxx_users` is kept as an alias for older firewalls), created with `bin/console switchyard:user:create`.

| Role | Can |
| --- | --- |
| `ROLE_FLUXX_VIEWER` | see every screen |
| `ROLE_FLUXX_OPERATOR` | also relaunch, cancel, rebuild a report |
| `ROLE_SWITCHYARD_ADMIN` | also the runtime, health and configuration pages, and the users |

`ROLE_FLUXX_USER` and `ROLE_ADMIN` still work for applications coming from Fluxx 1.x.

With `fluxx.security.enabled: false`, grant these roles from the application's own user provider. The `switchyard` skill has the complete firewall for one or several products. Its minimum for Fluxx:

```yaml
security:
    access_control:
        - { path: ^/switchyard/login, roles: PUBLIC_ACCESS }
        - { path: ^/switchyard/fluxx/assets, roles: PUBLIC_ACCESS }
        - { path: ^/switchyard/fluxx, roles: ROLE_FLUXX_VIEWER }
        - { path: ^/switchyard, roles: ROLE_USER }
```
