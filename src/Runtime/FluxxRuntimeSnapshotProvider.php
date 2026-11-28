<?php

declare(strict_types=1);

namespace Fluxx\Runtime;

use Fluxx\Entity\RuntimeWorkerState;
use Fluxx\Entity\WorkflowExecutionLock;
use Fluxx\Reporting\WorkflowStepRunStatistics;
use Fluxx\Repository\RuntimeWorkerStateRepository;
use Fluxx\Repository\WorkflowExecutionLockRepository;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Runtime\RateLimiter\RateLimiterSnapshotProvider;
use Fluxx\StepType\StepTypeRegistry;
use Fluxx\Workflow\Message\RunWorkflowStepMessage;
use Fluxx\Workflow\Progress\StepProgressStoreInterface;
use Fluxx\Workflow\SynchronizationRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Redis\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisReceiver;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final readonly class FluxxRuntimeSnapshotProvider
{
    private const MESSAGE_LIMIT = 100;
    private const ACTIVE_CONSUMER_IDLE_THRESHOLD_MS = 5000;
    private const ORPHAN_WORKER_HEARTBEAT_TTL_MS = 30000;

    public function __construct(
        #[Autowire('%env(MESSENGER_TRANSPORT_FLUXX_DSN)%')]
        private string $fluxxTransportDsn,
        #[Autowire(service: '.signing.messenger.default_serializer')]
        private SerializerInterface $transportSerializer,
        private RuntimeWorkerStateRepository $runtimeWorkerStateRepository,
        private WorkflowExecutionLockRepository $workflowExecutionLockRepository,
        private WorkflowRunRepository $workflowRunRepository,
        private WorkflowStepRunStatistics $workflowStepRunStatistics,
        private SynchronizationRegistry $registry,
        private StepTypeRegistry $stepTypeRegistry,
        private RateLimiterSnapshotProvider $rateLimiterSnapshotProvider,
        #[Autowire('%fluxx.runtime.transport_name%')]
        private string $transportName = 'fluxx',
        private ?StepProgressStoreInterface $stepProgressStore = null,
        private ?FluxxTransports $transports = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $refreshedAt = new \DateTimeImmutable();

        try {
            return $this->buildSnapshot($refreshedAt);
        } catch (\Throwable $exception) {
            return [
                'ok' => false,
                'refreshedAt' => $refreshedAt->format(\DATE_ATOM),
                'error' => $exception->getMessage(),
                'summary' => [
                    'backlogCount' => 0,
                    'inFlightCount' => 0,
                    'consumerCount' => 0,
                    'activeLockCount' => 0,
                    'visibleMessageCount' => 0,
                    'oldestMessageAgeMs' => null,
                    'oldestPendingAgeMs' => null,
                ],
                'queue' => [
                    'name' => $this->transportName,
                    'stream' => null,
                    'group' => null,
                ],
                'queues' => [],
                'workers' => [],
                'activeLocks' => [],
                'messages' => [],
                'rateLimiters' => ['ok' => false, 'error' => null, 'limiters' => []],
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSnapshot(\DateTimeImmutable $refreshedAt): array
    {
        $queues = [];
        $redisSnapshots = [];
        $envelopes = [];
        $backlogCount = 0;

        // Continuation first, the order workers read them in: its messages are the next to run.
        foreach ($this->transportDsns() as $name => $dsn) {
            $receiver = $this->createFluxxReceiver($dsn);
            $redisSnapshot = $this->fetchRedisSnapshot($dsn, $refreshedAt);
            $queueBacklog = $receiver->getMessageCount();
            $remaining = self::MESSAGE_LIMIT - \count($envelopes);

            if ($remaining > 0) {
                foreach ($receiver->all($remaining) as $envelope) {
                    $envelopes[] = $envelope;
                }
            }

            $backlogCount += $queueBacklog;
            $redisSnapshots[] = $redisSnapshot;
            $queues[] = [
                'name' => $name,
                'stream' => $redisSnapshot['stream'],
                'group' => $redisSnapshot['group'],
                'backlogCount' => $queueBacklog,
                'inFlightCount' => $redisSnapshot['pendingCount'],
                'consumerCount' => \count($redisSnapshot['workers']),
                'oldestMessageAgeMs' => $redisSnapshot['oldestMessageAgeMs'],
                'oldestPendingAgeMs' => $redisSnapshot['oldestPendingAgeMs'],
            ];
        }

        $redisSnapshot = self::mergeRedisSnapshots($redisSnapshots);
        $workerRows = $this->mergeWorkerRuntimeState($redisSnapshot['workers'], $refreshedAt);
        $visibleWorkerRows = array_values(array_filter(
            $workerRows,
            static fn (array $worker): bool => !\in_array($worker['state'] ?? null, ['offline', 'stopped'], true),
        ));
        $messages = $this->buildMessageRows($envelopes, $redisSnapshot['pendingById'], $refreshedAt);
        $activeLocks = $this->buildActiveLockRows();
        $mainQueue = $queues[array_key_last($queues)];

        return [
            'ok' => true,
            'refreshedAt' => $refreshedAt->format(\DATE_ATOM),
            'summary' => [
                'backlogCount' => $backlogCount,
                'inFlightCount' => $redisSnapshot['pendingCount'],
                'consumerCount' => \count($visibleWorkerRows),
                'activeLockCount' => \count($activeLocks),
                'visibleMessageCount' => \count($messages),
                'oldestMessageAgeMs' => $redisSnapshot['oldestMessageAgeMs'],
                'oldestPendingAgeMs' => $redisSnapshot['oldestPendingAgeMs'],
            ],
            'queue' => [
                'name' => $mainQueue['name'],
                'stream' => $mainQueue['stream'],
                'group' => $mainQueue['group'],
            ],
            'queues' => $queues,
            'workers' => $workerRows,
            'activeLocks' => $activeLocks,
            'messages' => $messages,
            'rateLimiters' => $this->rateLimiterSnapshotProvider->snapshot($refreshedAt),
        ];
    }

    /**
     * @return array<string, string> DSN by transport name, continuation first
     */
    private function transportDsns(): array
    {
        return $this->transports?->dsns() ?? [$this->transportName => $this->fluxxTransportDsn];
    }

    /**
     * One view over the streams of all Fluxx transports. A worker reads every stream under the same
     * consumer name: it is one worker, with its pending messages added up and its most recent read.
     *
     * @param list<array{
     *     stream: string,
     *     group: string,
     *     pendingCount: int,
     *     oldestMessageAgeMs: ?int,
     *     oldestPendingAgeMs: ?int,
     *     workers: list<array<string, mixed>>,
     *     pendingById: array<string, array{consumerName: string, idleMs: int, deliveryCount: int}>
     * }> $snapshots
     *
     * @return array{
     *     pendingCount: int,
     *     oldestMessageAgeMs: ?int,
     *     oldestPendingAgeMs: ?int,
     *     workers: list<array<string, mixed>>,
     *     pendingById: array<string, array{consumerName: string, idleMs: int, deliveryCount: int}>
     * }
     */
    public static function mergeRedisSnapshots(array $snapshots): array
    {
        $pendingCount = 0;
        $oldestMessageAgeMs = null;
        $oldestPendingAgeMs = null;
        $workersByName = [];
        $pendingById = [];

        foreach ($snapshots as $snapshot) {
            $pendingCount += $snapshot['pendingCount'];
            $pendingById += $snapshot['pendingById'];

            if (null !== $snapshot['oldestMessageAgeMs']) {
                $oldestMessageAgeMs = max($oldestMessageAgeMs ?? 0, $snapshot['oldestMessageAgeMs']);
            }

            if (null !== $snapshot['oldestPendingAgeMs']) {
                $oldestPendingAgeMs = max($oldestPendingAgeMs ?? 0, $snapshot['oldestPendingAgeMs']);
            }

            foreach ($snapshot['workers'] as $worker) {
                $name = (string) $worker['name'];
                $known = $workersByName[$name] ?? null;

                if (null === $known) {
                    $workersByName[$name] = $worker;

                    continue;
                }

                $mostRecent = $worker['idleMs'] < $known['idleMs'] ? $worker : $known;
                $mostRecent['pendingCount'] = $known['pendingCount'] + $worker['pendingCount'];
                $workersByName[$name] = $mostRecent;
            }
        }

        $workers = array_values($workersByName);
        usort(
            $workers,
            static fn (array $left, array $right): int => [$right['pendingCount'], $left['idleMs']] <=> [$left['pendingCount'], $right['idleMs']],
        );

        return [
            'pendingCount' => $pendingCount,
            'oldestMessageAgeMs' => $oldestMessageAgeMs,
            'oldestPendingAgeMs' => $oldestPendingAgeMs,
            'workers' => $workers,
            'pendingById' => $pendingById,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildActiveLockRows(): array
    {
        $rows = [];
        $locks = $this->workflowExecutionLockRepository->findActiveOrdered();
        // One query for every owner run: a burst of webhooks holds thousands of locks.
        $runs = $this->workflowRunRepository->findByRunIdsIndexed(array_map(
            static fn (WorkflowExecutionLock $lock): string => $lock->ownerRunId(),
            $locks,
        ));

        foreach ($locks as $lock) {
            $run = $runs[$lock->ownerRunId()] ?? null;
            $workflowName = $lock->workflowName();

            if (null !== $run && $this->registry->has($workflowName)) {
                $workflowName = $this->registry->get($workflowName)->definition()->name();
            }

            $rows[] = [
                'workflowCode' => $lock->workflowName(),
                'workflowName' => $workflowName,
                'runId' => $lock->ownerRunId(),
                'status' => $run?->status()->value,
                'scope' => $lock->scope()->value,
                'lockKey' => $lock->lockKey(),
                'businessPartitionKey' => $lock->businessPartitionKey(),
                'acquiredAt' => $lock->acquiredAt()->format(\DATE_ATOM),
            ];
        }

        return $rows;
    }

    private function createFluxxReceiver(string $dsn): RedisReceiver
    {
        return new RedisReceiver(
            Connection::fromDsn($dsn, []),
            $this->transportSerializer,
        );
    }

    /**
     * @param array<string, array{consumerName: string, idleMs: int, deliveryCount: int}> $pendingById
     * @param list<Envelope>                                                              $envelopes
     *
     * @return list<array<string, mixed>>
     */
    private function buildMessageRows(array $envelopes, array $pendingById, \DateTimeImmutable $refreshedAt): array
    {
        $messageRows = [];
        $runIds = [];
        $stepCodes = [];

        foreach ($envelopes as $envelope) {
            $message = $envelope->getMessage();

            if (!$message instanceof RunWorkflowStepMessage) {
                continue;
            }

            $transportId = $envelope->last(TransportMessageIdStamp::class)?->getId();

            if (null === $transportId) {
                continue;
            }

            $runIds[] = $message->runId();
            $stepCodes[] = $message->stepCode();
            $messageRows[] = [
                'id' => $transportId,
                'runId' => $message->runId(),
                'stepCode' => $message->stepCode(),
                'pending' => $pendingById[$transportId] ?? null,
            ];
        }

        $runMap = $this->workflowRunRepository->findByRunIdsIndexed($runIds);
        $stepRunMap = $this->workflowStepRunStatistics->findLatestByWorkflowRunsAndStepNamesIndexed(
            array_values($runMap),
            $stepCodes,
        );
        $definitions = [];
        $rows = [];

        foreach ($messageRows as $messageRow) {
            $run = $runMap[$messageRow['runId']] ?? null;
            $workflowCode = $run?->workflowName();

            if (null !== $workflowCode && !isset($definitions[$workflowCode]) && $this->registry->has($workflowCode)) {
                $definitions[$workflowCode] = $this->registry->get($workflowCode)->definition();
            }

            $definition = null !== $workflowCode ? ($definitions[$workflowCode] ?? null) : null;
            $stepDefinition = null;

            if (null !== $definition) {
                try {
                    $stepDefinition = $definition->step($messageRow['stepCode']);
                } catch (\InvalidArgumentException) {
                    $stepDefinition = null;
                }
            }

            $stepRun = $stepRunMap[$messageRow['runId'].'::'.$messageRow['stepCode']] ?? null;
            $typeCode = $stepDefinition?->type() ?? $stepRun['stepType'] ?? 'custom';
            $stepType = $this->stepTypeRegistry->get($typeCode);
            $stepErrorPayload = \is_array($stepRun['errorPayload'] ?? null) ? $stepRun['errorPayload'] : null;

            $rows[] = [
                'id' => $messageRow['id'],
                'state' => null === $messageRow['pending'] ? 'queued' : 'in_flight',
                'consumerName' => $messageRow['pending']['consumerName'] ?? null,
                'deliveryCount' => $messageRow['pending']['deliveryCount'] ?? null,
                'idleMs' => $messageRow['pending']['idleMs'] ?? null,
                'enqueuedAt' => $this->formatRedisMessageTimestamp($messageRow['id']),
                'ageMs' => $this->resolveRedisMessageAge($messageRow['id'], $refreshedAt),
                'workflowCode' => $workflowCode,
                'workflowName' => $definition?->name() ?? $workflowCode,
                'workflowStatus' => $run?->status()->value,
                'runId' => $messageRow['runId'],
                'sourceSystem' => $run?->sourceSystem(),
                'targetSystem' => $run?->targetSystem(),
                'stepCode' => $messageRow['stepCode'],
                'stepName' => $stepDefinition?->name() ?? $messageRow['stepCode'],
                'stepType' => $typeCode,
                'stepTypeLabel' => $stepType->label(),
                'stepTypeTone' => $stepType->toneClass(),
                'stepTypeToneStyle' => $stepType->toneStyle(),
                'stepStatus' => $stepRun['status'] ?? 'pending',
                'durationMs' => $stepRun['durationMs'] ?? null,
                'memoryPeakBytes' => $stepRun['memoryPeakBytes'] ?? null,
                'errorCategory' => \is_string($stepErrorPayload['category'] ?? $run?->errorPayload()['category'] ?? null)
                    ? ($stepErrorPayload['category'] ?? $run?->errorPayload()['category'])
                    : null,
                'errorMessage' => $stepRun['errorMessage'] ?? $run?->errorMessage(),
            ];
        }

        return $rows;
    }

    /**
     * @return array{
     *     stream: string,
     *     group: string,
     *     pendingCount: int,
     *     oldestMessageAgeMs: ?int,
     *     oldestPendingAgeMs: ?int,
     *     workers: list<array<string, mixed>>,
     *     pendingById: array<string, array{consumerName: string, idleMs: int, deliveryCount: int}>
     * }
     */
    private function fetchRedisSnapshot(string $dsn, \DateTimeImmutable $refreshedAt): array
    {
        $config = $this->parseRedisDsn($dsn);
        $redis = $this->createRedisClient($config);
        $workers = $this->normalizeRedisMapList($redis->rawCommand('XINFO', 'CONSUMERS', $config['stream'], $config['group']) ?: []);
        $pendingSummary = $redis->rawCommand('XPENDING', $config['stream'], $config['group']) ?: [];
        $pendingDetails = $redis->rawCommand('XPENDING', $config['stream'], $config['group'], '-', '+', (string) self::MESSAGE_LIMIT) ?: [];
        $oldestMessage = $redis->xRange($config['stream'], '-', '+', 1) ?: [];
        $pendingById = [];
        $oldestPendingAgeMs = null;

        foreach ($pendingDetails as $detail) {
            if (!\is_array($detail) || \count($detail) < 4) {
                continue;
            }

            $messageId = (string) $detail[0];
            $idleMs = (int) $detail[2];

            $pendingById[$messageId] = [
                'consumerName' => (string) $detail[1],
                'idleMs' => $idleMs,
                'deliveryCount' => (int) $detail[3],
            ];

            if (null === $oldestPendingAgeMs || $idleMs > $oldestPendingAgeMs) {
                $oldestPendingAgeMs = $idleMs;
            }
        }

        $workerRows = [];

        foreach ($workers as $worker) {
            $idleMs = (int) ($worker['idle'] ?? 0);

            $workerRows[] = [
                'name' => (string) ($worker['name'] ?? 'unknown'),
                'pendingCount' => (int) ($worker['pending'] ?? 0),
                'idleMs' => $idleMs,
                'lastSeenAt' => $this->subtractMilliseconds($refreshedAt, $idleMs)->format(\DATE_ATOM),
                'state' => $idleMs <= self::ACTIVE_CONSUMER_IDLE_THRESHOLD_MS ? 'active' : 'idle',
            ];
        }

        usort(
            $workerRows,
            static fn (array $left, array $right): int => [$right['pendingCount'], $left['idleMs']] <=> [$left['pendingCount'], $right['idleMs']],
        );

        $oldestMessageId = \is_array($oldestMessage) ? (string) array_key_first($oldestMessage) : null;

        return [
            'stream' => $config['stream'],
            'group' => $config['group'],
            'pendingCount' => isset($pendingSummary[0]) ? (int) $pendingSummary[0] : 0,
            'oldestMessageAgeMs' => null !== $oldestMessageId ? $this->resolveRedisMessageAge($oldestMessageId, $refreshedAt) : null,
            'oldestPendingAgeMs' => $oldestPendingAgeMs,
            'workers' => $workerRows,
            'pendingById' => $pendingById,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeRedisMapList(mixed $reply): array
    {
        if (!\is_array($reply)) {
            return [];
        }

        $normalized = [];

        foreach ($reply as $item) {
            if (!\is_array($item)) {
                continue;
            }

            $normalized[] = $this->normalizeRedisMap($item);
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private function normalizeRedisMap(array $item): array
    {
        if (array_is_list($item)) {
            $normalized = [];
            $count = \count($item);

            for ($index = 0; $index + 1 < $count; $index += 2) {
                if (!\is_string($item[$index])) {
                    continue;
                }

                $normalized[$item[$index]] = $item[$index + 1];
            }

            return $normalized;
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createRedisClient(array $config): \Redis
    {
        if (!class_exists(\Redis::class)) {
            throw new \RuntimeException('The Redis extension is required to monitor the fluxx transport.');
        }

        $redis = new \Redis();

        if (!$redis->connect($config['host'], $config['port'], 2.0)) {
            throw new \RuntimeException('Could not connect to Redis for runtime monitoring.');
        }

        if (null !== $config['password'] && '' !== $config['password']) {
            $redis->auth($config['password']);
        }

        if (null !== $config['database']) {
            $redis->select($config['database']);
        }

        return $redis;
    }

    /**
     * @return array{host: string, port: int, password: ?string, database: ?int, stream: string, group: string}
     */
    private function parseRedisDsn(string $dsn): array
    {
        $parts = parse_url($dsn);

        if (false === $parts || !isset($parts['host'])) {
            throw new \RuntimeException('The fluxx transport DSN is invalid.');
        }

        $pathParts = array_values(array_filter(explode('/', trim((string) ($parts['path'] ?? ''), '/'))));

        if (($pathParts[0] ?? null) === null || ($pathParts[1] ?? null) === null) {
            throw new \RuntimeException('The fluxx transport DSN must define a stream and a consumer group.');
        }

        parse_str($parts['query'] ?? '', $query);

        return [
            'host' => (string) $parts['host'],
            'port' => isset($parts['port']) ? (int) $parts['port'] : 6379,
            'password' => isset($parts['pass']) ? (string) $parts['pass'] : null,
            'database' => isset($query['dbindex']) ? (int) $query['dbindex'] : null,
            'stream' => $pathParts[0],
            'group' => $pathParts[1],
        ];
    }

    private function resolveRedisMessageAge(string $messageId, \DateTimeImmutable $refreshedAt): ?int
    {
        $timestamp = $this->extractRedisMessageTimestamp($messageId);

        if (null === $timestamp) {
            return null;
        }

        return max((int) ($refreshedAt->format('Uv') - $timestamp), 0);
    }

    private function formatRedisMessageTimestamp(string $messageId): ?string
    {
        $timestamp = $this->extractRedisMessageTimestamp($messageId);

        if (null === $timestamp) {
            return null;
        }

        return \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $timestamp / 1000))?->format(\DATE_ATOM);
    }

    private function extractRedisMessageTimestamp(string $messageId): ?int
    {
        [$milliseconds] = explode('-', $messageId, 2);

        return ctype_digit($milliseconds) ? (int) $milliseconds : null;
    }

    /**
     * @param list<array<string, mixed>> $redisWorkers
     *
     * @return list<array<string, mixed>>
     */
    private function mergeWorkerRuntimeState(array $redisWorkers, \DateTimeImmutable $refreshedAt): array
    {
        $workerStates = $this->runtimeWorkerStateRepository->findIndexedByTransportName($this->transportName);
        $workflowDefinitions = [];
        $workerRows = [];
        $seenWorkerNames = [];

        foreach ($redisWorkers as $worker) {
            $workerState = isset($worker['name']) ? ($workerStates[$worker['name']] ?? null) : null;

            if ('stopped' === $workerState?->status()) {
                if (isset($worker['name'])) {
                    $seenWorkerNames[(string) $worker['name']] = true;
                }
                continue;
            }

            $workerRows[] = $this->buildWorkerRow($worker, $workerState, $workflowDefinitions, $refreshedAt);

            if (isset($worker['name'])) {
                $seenWorkerNames[(string) $worker['name']] = true;
            }
        }

        foreach ($workerStates as $workerName => $workerState) {
            if (
                isset($seenWorkerNames[$workerName])
                || 'stopped' === $workerState->status()
                || $this->resolveDateAgeMs($workerState->lastHeartbeatAt(), $refreshedAt) > self::ORPHAN_WORKER_HEARTBEAT_TTL_MS
            ) {
                continue;
            }

            $workerRows[] = $this->buildWorkerRow([
                'name' => $workerName,
                'state' => $workerState->status(),
                'pendingCount' => 0,
                'idleMs' => $this->resolveDateAgeMs($workerState->lastHeartbeatAt(), $refreshedAt),
                'lastSeenAt' => $workerState->lastHeartbeatAt()->format(\DATE_ATOM),
            ], $workerState, $workflowDefinitions, $refreshedAt);
        }

        usort(
            $workerRows,
            static fn (array $left, array $right): int => [
                'processing' === $right['state'],
                $right['pendingCount'],
                $left['name'],
            ] <=> [
                'processing' === $left['state'],
                $left['pendingCount'],
                $right['name'],
            ],
        );

        return $workerRows;
    }

    /**
     * @param array<string, mixed> $redisWorker
     * @param array<string, mixed> $workflowDefinitions
     *
     * @return array<string, mixed>
     */
    private function buildWorkerRow(
        array $redisWorker,
        ?RuntimeWorkerState $workerState,
        array &$workflowDefinitions,
        \DateTimeImmutable $refreshedAt,
    ): array {
        $workerStateAgeMs = null !== $workerState
            ? $this->resolveDateAgeMs($workerState->lastHeartbeatAt(), $refreshedAt)
            : null;
        $state = $this->resolveWorkerDisplayState($redisWorker, $workerState, $workerStateAgeMs);
        $isProcessing = 'processing' === $state;
        $workflowDefinition = null;
        $stepDefinition = null;
        $workflowCode = $isProcessing ? $workerState?->workflowCode() : null;
        $stepCode = $isProcessing ? $workerState?->stepCode() : null;

        if (null !== $workflowCode && $this->registry->has($workflowCode)) {
            $workflowDefinitions[$workflowCode] ??= $this->registry->get($workflowCode)->definition();
            $workflowDefinition = $workflowDefinitions[$workflowCode];
        }

        if (null !== $workflowDefinition && null !== $stepCode) {
            try {
                $stepDefinition = $workflowDefinition->step($stepCode);
            } catch (\InvalidArgumentException) {
                $stepDefinition = null;
            }
        }

        $stepTypeCode = $stepDefinition?->type();
        $stepType = null !== $stepTypeCode ? $this->stepTypeRegistry->get($stepTypeCode) : null;

        return [
            'name' => (string) ($redisWorker['name'] ?? $workerState?->workerName() ?? '-'),
            'state' => $state,
            'pendingCount' => (int) ($redisWorker['pendingCount'] ?? 0),
            'idleMs' => isset($redisWorker['idleMs'])
                ? (int) $redisWorker['idleMs']
                : $workerStateAgeMs,
            'lastSeenAt' => $workerState?->lastHeartbeatAt()->format(\DATE_ATOM) ?? ($redisWorker['lastSeenAt'] ?? null),
            'host' => $workerState?->host(),
            'pid' => $workerState?->pid(),
            'receiverName' => $workerState?->receiverName(),
            'memoryBytes' => $workerState?->memoryBytes(),
            'currentMessageClass' => $isProcessing ? $workerState?->currentMessageClass() : null,
            'currentTransportMessageId' => $isProcessing ? $workerState?->currentTransportMessageId() : null,
            'workflowCode' => $workflowCode,
            'workflowName' => $workflowDefinition?->name() ?? $workflowCode,
            'runId' => $isProcessing ? $workerState?->runId() : null,
            'stepCode' => $stepCode,
            'stepName' => $stepDefinition?->name() ?? $stepCode,
            'stepType' => $stepTypeCode,
            'stepTypeLabel' => $stepType?->label(),
            'stepTypeTone' => $stepType?->toneClass(),
            'stepTypeToneStyle' => $stepType?->toneStyle(),
            'processingStartedAt' => $isProcessing ? $workerState?->startedProcessingAt()?->format(\DATE_ATOM) : null,
            'processingDurationMs' => $isProcessing && null !== $workerState?->startedProcessingAt()
                ? $this->resolveDateAgeMs($workerState->startedProcessingAt(), $refreshedAt)
                : null,
            'stepProgress' => $isProcessing ? $this->resolveStepProgress($workerState?->runId(), $stepCode) : null,
        ];
    }

    /**
     * @return array{done: int, total: int, label: string, percent: int}|null
     */
    private function resolveStepProgress(?string $runId, ?string $stepCode): ?array
    {
        if (null === $this->stepProgressStore || null === $runId || null === $stepCode) {
            return null;
        }

        $progress = $this->stepProgressStore->forRun($runId)[$stepCode] ?? null;

        return null === $progress ? null : [
            'done' => $progress->done(),
            'total' => $progress->total(),
            'label' => $progress->label(),
            'percent' => $progress->percent(),
        ];
    }

    /**
     * @param array<string, mixed> $redisWorker
     */
    private function resolveWorkerDisplayState(
        array $redisWorker,
        ?RuntimeWorkerState $workerState,
        ?int $workerStateAgeMs,
    ): string {
        $redisState = isset($redisWorker['state']) ? (string) $redisWorker['state'] : null;
        $workerStatus = $workerState?->status();
        $hasFreshHeartbeat = null !== $workerStateAgeMs && $workerStateAgeMs <= self::ORPHAN_WORKER_HEARTBEAT_TTL_MS;

        if ('stopped' === $workerStatus) {
            return 'stopped';
        }

        if (!$hasFreshHeartbeat) {
            return 'offline';
        }

        if ('processing' === $workerStatus && $hasFreshHeartbeat) {
            return 'processing';
        }

        return $redisState ?? $workerStatus ?? 'idle';
    }

    private function resolveDateAgeMs(\DateTimeImmutable $dateTime, \DateTimeImmutable $refreshedAt): int
    {
        return max((int) $refreshedAt->format('Uv') - (int) $dateTime->format('Uv'), 0);
    }

    private function subtractMilliseconds(\DateTimeImmutable $dateTime, int $milliseconds): \DateTimeImmutable
    {
        $targetTimestamp = ((int) $dateTime->format('Uv')) - max($milliseconds, 0);

        return \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $targetTimestamp / 1000)) ?: $dateTime;
    }
}
