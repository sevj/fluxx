<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use Composer\InstalledVersions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Fluxx\Operations\RuntimeInspector;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Service\ResetInterface;

final class SystemHealth implements ResetInterface
{
    private ?SystemHealthView $view = null;

    /** @var array<string, bool> whether a table exists, looked for once per process: a missing one stays missing until a deploy */
    private array $tables = [];

    public function __construct(
        private readonly RuntimeInspector $runtimeInspector,
        private readonly Connection $connection,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    /**
     * Read once per request: the health report, the alert signals and the home page each ask for it.
     */
    public function current(): SystemHealthView
    {
        return $this->view ??= $this->read();
    }

    public function reset(): void
    {
        $this->view = null;
    }

    private function read(): SystemHealthView
    {
        $snapshot = $this->runtimeInspector->snapshot();
        $refreshedAt = new \DateTimeImmutable((string) ($snapshot['refreshedAt'] ?? 'now'));
        $summary = \is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $workers = \is_array($snapshot['workers'] ?? null) ? $snapshot['workers'] : [];
        $activeLocks = \is_array($snapshot['activeLocks'] ?? null) ? $snapshot['activeLocks'] : [];
        $findings = [];

        if (($snapshot['ok'] ?? false) !== true) {
            $findings[] = new SystemHealthFindingView(
                'critical',
                new TranslatableMessage('system_health.finding.snapshot_failed.title', [], 'fluxx'),
                isset($snapshot['error']) ? (string) $snapshot['error'] : new TranslatableMessage('system_health.detail.snapshot_failed', [], 'fluxx'),
            );

            return new SystemHealthView(
                ok: false,
                overallState: 'critical',
                refreshedAt: $refreshedAt,
                summary: $summary,
                facts: $this->buildFacts($summary),
                metrics: $this->buildMetrics($summary, $findings),
                checks: $this->buildChecks($summary, $workers, $activeLocks, $findings, false, $refreshedAt),
                findings: $findings,
                workers: $workers,
                activeLocks: $activeLocks,
            );
        }

        $backlogCount = (int) ($summary['backlogCount'] ?? 0);
        $inFlightCount = (int) ($summary['inFlightCount'] ?? 0);
        $consumerCount = (int) ($summary['consumerCount'] ?? 0);
        $activeLockCount = (int) ($summary['activeLockCount'] ?? 0);
        $oldestPendingAgeMs = isset($summary['oldestPendingAgeMs']) ? (int) $summary['oldestPendingAgeMs'] : null;

        if (0 === $consumerCount) {
            $findings[] = new SystemHealthFindingView(
                ($backlogCount > 0 || $inFlightCount > 0) ? 'critical' : 'warning',
                new TranslatableMessage('system_health.finding.no_worker.title', [], 'fluxx'),
                ($backlogCount > 0 || $inFlightCount > 0)
                    ? new TranslatableMessage('system_health.finding.no_worker.busy', [], 'fluxx')
                    : new TranslatableMessage('system_health.finding.no_worker.idle', [], 'fluxx'),
            );
        }

        // A queue no worker reads, such as a continuation transport left out of messenger:consume.
        foreach (\is_array($snapshot['queues'] ?? null) ? $snapshot['queues'] : [] as $queue) {
            if ($consumerCount > 0 && (int) ($queue['backlogCount'] ?? 0) > 0 && 0 === (int) ($queue['consumerCount'] ?? 0)) {
                $findings[] = new SystemHealthFindingView(
                    'critical',
                    new TranslatableMessage('system_health.finding.queue_unconsumed.title', [], 'fluxx'),
                    new TranslatableMessage('system_health.finding.queue_unconsumed.message', [
                        '%count%' => (int) $queue['backlogCount'],
                        '%transport%' => (string) ($queue['name'] ?? '-'),
                    ], 'fluxx'),
                );
            }
        }

        if ($backlogCount >= 500) {
            $findings[] = new SystemHealthFindingView('critical', new TranslatableMessage('system_health.finding.backlog_high.title', [], 'fluxx'), new TranslatableMessage('system_health.finding.backlog.message', ['%count%' => $backlogCount], 'fluxx'));
        } elseif ($backlogCount >= 100) {
            $findings[] = new SystemHealthFindingView('warning', new TranslatableMessage('system_health.finding.backlog_growing.title', [], 'fluxx'), new TranslatableMessage('system_health.finding.backlog.message', ['%count%' => $backlogCount], 'fluxx'));
        }

        if (null !== $oldestPendingAgeMs) {
            if ($oldestPendingAgeMs >= 300000) {
                $findings[] = new SystemHealthFindingView('critical', new TranslatableMessage('system_health.finding.pending_too_old.title', [], 'fluxx'), new TranslatableMessage('system_health.finding.pending.message', ['%seconds%' => (int) floor($oldestPendingAgeMs / 1000)], 'fluxx'));
            } elseif ($oldestPendingAgeMs >= 60000) {
                $findings[] = new SystemHealthFindingView('warning', new TranslatableMessage('system_health.finding.pending_aging.title', [], 'fluxx'), new TranslatableMessage('system_health.finding.pending.message', ['%seconds%' => (int) floor($oldestPendingAgeMs / 1000)], 'fluxx'));
            }
        }

        foreach ($workers as $worker) {
            $workerState = (string) ($worker['state'] ?? '');

            if ('stopped' === $workerState) {
                $findings[] = new SystemHealthFindingView(
                    'critical',
                    new TranslatableMessage('system_health.finding.worker_stopped.title', [], 'fluxx'),
                    new TranslatableMessage('system_health.finding.worker_stopped.message', ['%name%' => (string) ($worker['name'] ?? '-')], 'fluxx'),
                );
            }
        }

        foreach ($activeLocks as $lock) {
            $acquiredAt = isset($lock['acquiredAt']) && \is_string($lock['acquiredAt']) ? new \DateTimeImmutable($lock['acquiredAt']) : null;

            if (null === $acquiredAt) {
                continue;
            }

            $ageSeconds = max($refreshedAt->getTimestamp() - $acquiredAt->getTimestamp(), 0);

            if ($ageSeconds >= 1800) {
                $findings[] = new SystemHealthFindingView(
                    'critical',
                    new TranslatableMessage('system_health.finding.lock_too_long.title', [], 'fluxx'),
                    new TranslatableMessage('system_health.finding.lock.message', ['%key%' => (string) ($lock['lockKey'] ?? '-'), '%minutes%' => (int) floor($ageSeconds / 60)], 'fluxx'),
                );
            } elseif ($ageSeconds >= 600) {
                $findings[] = new SystemHealthFindingView(
                    'warning',
                    new TranslatableMessage('system_health.finding.lock_old.title', [], 'fluxx'),
                    new TranslatableMessage('system_health.finding.lock.message', ['%key%' => (string) ($lock['lockKey'] ?? '-'), '%minutes%' => (int) floor($ageSeconds / 60)], 'fluxx'),
                );
            }
        }

        if ($activeLockCount > 0 && [] === $findings) {
            $findings[] = new SystemHealthFindingView(
                'warning',
                new TranslatableMessage('system_health.finding.active_locks.title', [], 'fluxx'),
                new TranslatableMessage('system_health.finding.active_locks.message', ['%count%' => $activeLockCount], 'fluxx'),
            );
        }

        $overallState = 'healthy';

        foreach ($findings as $finding) {
            if ('critical' === $finding->state()) {
                $overallState = 'critical';
                break;
            }

            if ('warning' === $finding->state()) {
                $overallState = 'warning';
            }
        }

        return new SystemHealthView(
            ok: true,
            overallState: $overallState,
            refreshedAt: $refreshedAt,
            summary: $summary,
            facts: $this->buildFacts($summary),
            metrics: $this->buildMetrics($summary, $findings),
            checks: $this->buildChecks($summary, $workers, $activeLocks, $findings, true, $refreshedAt),
            findings: $findings,
            workers: $workers,
            activeLocks: $activeLocks,
        );
    }

    /**
     * @param array<string, mixed> $summary
     *
     * @return list<SystemHealthFactView>
     */
    private function buildFacts(array $summary): array
    {
        $backlogCount = (int) ($summary['backlogCount'] ?? 0);
        $oldestPendingAgeMs = isset($summary['oldestPendingAgeMs']) ? (int) $summary['oldestPendingAgeMs'] : null;
        $failedMessageCount = $this->failedMessageCount();

        return [
            new SystemHealthFactView('system_health.fact_php', \PHP_VERSION),
            new SystemHealthFactView('system_health.fact_symfony', $this->symfonyVersion()),
            new SystemHealthFactView('system_health.fact_environment', $this->environment),
            new SystemHealthFactView('system_health.fact_opcache', $this->opcacheStatus(), $this->opcacheEnabled() ? 'default' : 'warning', new TranslatableMessage($this->opcacheEnabled() ? 'system_health.opcache_enabled' : 'system_health.opcache_disabled', [], 'fluxx')),
            new SystemHealthFactView('system_health.fact_db_size', $this->databaseSize()),
            new SystemHealthFactView('system_health.fact_cache', $this->formatBytes($this->directorySize($this->projectDir.'/var/cache'))),
            new SystemHealthFactView('system_health.fact_logs', $this->formatBytes($this->directorySize($this->projectDir.'/var/log'))),
            new SystemHealthFactView('system_health.fact_disk', $this->diskUsage(), wording: $this->diskUsageWording()),
            new SystemHealthFactView('system_health.fact_migrations', $this->migrationStatus()),
        ];
    }

    /**
     * @param array<string, mixed>          $summary
     * @param list<SystemHealthFindingView> $findings
     *
     * @return list<SystemHealthMetricView>
     */
    private function buildMetrics(array $summary, array $findings): array
    {
        $criticalCount = 0;
        $warningCount = 0;

        foreach ($findings as $finding) {
            if ('critical' === $finding->state()) {
                ++$criticalCount;
                continue;
            }

            if ('warning' === $finding->state()) {
                ++$warningCount;
            }
        }

        $backlogCount = (int) ($summary['backlogCount'] ?? 0);
        $inFlightCount = (int) ($summary['inFlightCount'] ?? 0);
        $consumerCount = (int) ($summary['consumerCount'] ?? 0);
        $activeLockCount = (int) ($summary['activeLockCount'] ?? 0);
        $oldestPendingAgeMs = isset($summary['oldestPendingAgeMs']) ? (int) $summary['oldestPendingAgeMs'] : null;

        return [
            new SystemHealthMetricView('system_health.metric_snapshot', $criticalCount > 0 ? 'degraded' : 'ok', $criticalCount > 0 ? 'error' : 'default'),
            new SystemHealthMetricView('system_health.metric_consumers', (string) $consumerCount, 0 === $consumerCount ? 'error' : 'default'),
            new SystemHealthMetricView('system_health.metric_backlog', (string) $backlogCount, $backlogCount >= 500 ? 'error' : ($backlogCount >= 100 ? 'warning' : 'default')),
            new SystemHealthMetricView('system_health.metric_in_flight', (string) $inFlightCount),
            new SystemHealthMetricView('system_health.metric_active_locks', (string) $activeLockCount, $activeLockCount > 0 ? 'warning' : 'default'),
            new SystemHealthMetricView('system_health.metric_oldest_pending', $this->formatDuration($oldestPendingAgeMs), null !== $oldestPendingAgeMs && $oldestPendingAgeMs >= 300000 ? 'error' : (null !== $oldestPendingAgeMs && $oldestPendingAgeMs >= 60000 ? 'warning' : 'default')),
            new SystemHealthMetricView('system_health.metric_warning_count', (string) $warningCount, $warningCount > 0 ? 'warning' : 'default'),
            new SystemHealthMetricView('system_health.metric_critical_count', (string) $criticalCount, $criticalCount > 0 ? 'error' : 'default'),
        ];
    }

    /**
     * @param array<string, mixed>          $summary
     * @param list<array<string, mixed>>    $workers
     * @param list<array<string, mixed>>    $activeLocks
     * @param list<SystemHealthFindingView> $findings
     *
     * @return list<SystemHealthCheckView>
     */
    private function buildChecks(
        array $summary,
        array $workers,
        array $activeLocks,
        array $findings,
        bool $snapshotOk,
        \DateTimeImmutable $refreshedAt,
    ): array {
        $backlogCount = (int) ($summary['backlogCount'] ?? 0);
        $inFlightCount = (int) ($summary['inFlightCount'] ?? 0);
        $consumerCount = (int) ($summary['consumerCount'] ?? 0);
        $oldestPendingAgeMs = isset($summary['oldestPendingAgeMs']) ? (int) $summary['oldestPendingAgeMs'] : null;

        $stoppedWorkers = 0;
        $staleWorkers = 0;

        foreach ($workers as $worker) {
            if (($worker['state'] ?? null) === 'stopped') {
                ++$stoppedWorkers;
            }

            if (!isset($worker['lastSeenAt']) || !\is_string($worker['lastSeenAt'])) {
                continue;
            }

            $lastSeenAt = new \DateTimeImmutable($worker['lastSeenAt']);
            $ageSeconds = max($refreshedAt->getTimestamp() - $lastSeenAt->getTimestamp(), 0);

            if ($ageSeconds >= 120) {
                ++$staleWorkers;
            }
        }

        $oldLocks = 0;

        foreach ($activeLocks as $lock) {
            if (!isset($lock['acquiredAt']) || !\is_string($lock['acquiredAt'])) {
                continue;
            }

            $acquiredAt = new \DateTimeImmutable($lock['acquiredAt']);
            $ageSeconds = max($refreshedAt->getTimestamp() - $acquiredAt->getTimestamp(), 0);

            if ($ageSeconds >= 600) {
                ++$oldLocks;
            }
        }

        return [
            new SystemHealthCheckView(
                'system_health.check_snapshot',
                $snapshotOk ? 'healthy' : 'critical',
                $snapshotOk ? new TranslatableMessage('system_health.detail.snapshot_ok', [], 'fluxx') : new TranslatableMessage('system_health.detail.snapshot_failed', [], 'fluxx'),
            ),
            new SystemHealthCheckView(
                'system_health.check_workers',
                0 === $consumerCount ? (($backlogCount > 0 || $inFlightCount > 0) ? 'critical' : 'warning') : (($stoppedWorkers > 0 || $staleWorkers > 0) ? 'warning' : 'healthy'),
                0 === $consumerCount
                    ? new TranslatableMessage('system_health.detail.workers_none', [], 'fluxx')
                    : new TranslatableMessage('system_health.detail.workers', ['%consumers%' => $consumerCount, '%stopped%' => $stoppedWorkers, '%stale%' => $staleWorkers], 'fluxx'),
            ),
            new SystemHealthCheckView(
                'system_health.check_queue_pressure',
                $backlogCount >= 500 ? 'critical' : ($backlogCount >= 100 ? 'warning' : 'healthy'),
                new TranslatableMessage('system_health.detail.queue', ['%count%' => $backlogCount], 'fluxx'),
            ),
            new SystemHealthCheckView(
                'system_health.check_queue_latency',
                null !== $oldestPendingAgeMs && $oldestPendingAgeMs >= 300000 ? 'critical' : (null !== $oldestPendingAgeMs && $oldestPendingAgeMs >= 60000 ? 'warning' : 'healthy'),
                null === $oldestPendingAgeMs
                    ? new TranslatableMessage('system_health.detail.latency_none', [], 'fluxx')
                    : new TranslatableMessage('system_health.detail.latency', ['%age%' => $this->formatDuration($oldestPendingAgeMs)], 'fluxx'),
            ),
            new SystemHealthCheckView(
                'system_health.check_locks',
                $oldLocks > 0 ? 'warning' : 'healthy',
                new TranslatableMessage('system_health.detail.locks', ['%count%' => \count($activeLocks), '%old%' => $oldLocks], 'fluxx'),
            ),
            new SystemHealthCheckView(
                'system_health.check_alerts',
                $this->alertsState($findings),
                new TranslatableMessage('system_health.detail.alerts', ['%warnings%' => $this->countFindings($findings, 'warning'), '%critical%' => $this->countFindings($findings, 'critical')], 'fluxx'),
            ),
        ];
    }

    /**
     * @param list<SystemHealthFindingView> $findings
     */
    private function alertsState(array $findings): string
    {
        if ($this->countFindings($findings, 'critical') > 0) {
            return 'critical';
        }

        if ($this->countFindings($findings, 'warning') > 0) {
            return 'warning';
        }

        return 'healthy';
    }

    /**
     * @param list<SystemHealthFindingView> $findings
     */
    private function countFindings(array $findings, string $state): int
    {
        $count = 0;

        foreach ($findings as $finding) {
            if ($finding->state() === $state) {
                ++$count;
            }
        }

        return $count;
    }

    private function formatDuration(?int $durationMs): string
    {
        if (null === $durationMs) {
            return '-';
        }

        $seconds = (int) floor($durationMs / 1000);

        if ($seconds < 60) {
            return \sprintf('%ds', $seconds);
        }

        $minutes = (int) floor($seconds / 60);
        $remainingSeconds = $seconds % 60;

        if ($minutes < 60) {
            return $remainingSeconds > 0 ? \sprintf('%dm %02ds', $minutes, $remainingSeconds) : \sprintf('%dm', $minutes);
        }

        $hours = (int) floor($minutes / 60);
        $remainingMinutes = $minutes % 60;

        return $remainingMinutes > 0 ? \sprintf('%dh %02dm', $hours, $remainingMinutes) : \sprintf('%dh', $hours);
    }

    private function symfonyVersion(): string
    {
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('symfony/framework-bundle')) {
            return InstalledVersions::getPrettyVersion('symfony/framework-bundle') ?? Kernel::VERSION;
        }

        return Kernel::VERSION;
    }

    private function opcacheStatus(): string
    {
        return $this->opcacheEnabled() ? 'enabled' : 'disabled';
    }

    private function opcacheEnabled(): bool
    {
        if (!\function_exists('opcache_get_status')) {
            return false;
        }

        $status = opcache_get_status(false);

        return \is_array($status) && ($status['opcache_enabled'] ?? false) === true;
    }

    private function failedMessageCount(): int
    {
        try {
            // Asked before counting: on PostgreSQL a query on a missing table is logged as an error every minute, and
            // aborts the transaction it runs in.
            if (!$this->tableExists('messenger_messages')) {
                return 0;
            }

            return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'");
        } catch (\Throwable) {
            return 0;
        }
    }

    private function databaseSize(): string
    {
        try {
            $platform = $this->connection->getDatabasePlatform();

            if ($platform instanceof PostgreSQLPlatform) {
                return $this->formatBytes((int) $this->connection->fetchOne('SELECT pg_database_size(current_database())'));
            }

            if ($platform instanceof SQLitePlatform) {
                return $this->sqliteDatabaseSize();
            }

            if ($platform instanceof AbstractMySQLPlatform) {
                return $this->mysqlDatabaseSize();
            }

            return '-';
        } catch (\Throwable) {
            return '-';
        }
    }

    private function sqliteDatabaseSize(): string
    {
        $params = $this->connection->getParams();
        $path = $params['path'] ?? null;

        if (!\is_string($path) || '' === $path || !is_file($path)) {
            return '-';
        }

        return $this->formatBytes(filesize($path) ?: 0);
    }

    private function mysqlDatabaseSize(): string
    {
        $databaseName = $this->connection->getDatabase();

        if (null === $databaseName || '' === $databaseName) {
            return '-';
        }

        $bytes = $this->connection->fetchOne(
            'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = ?',
            [$databaseName],
        );

        return $this->formatBytes((int) $bytes);
    }

    private function diskUsageWording(): ?TranslatableMessage
    {
        $space = $this->diskSpace();

        return null === $space ? null : new TranslatableMessage('system_health.disk_usage', ['%free%' => $space['free'], '%used%' => $space['used']], 'fluxx');
    }

    private function diskUsage(): string
    {
        $space = $this->diskSpace();

        return null === $space ? '-' : \sprintf('%s free (%d%% used)', $space['free'], $space['used']);
    }

    /**
     * @return array{free: string, used: int}|null the free space, formatted, and the used share in percent
     */
    private function diskSpace(): ?array
    {
        $free = @disk_free_space($this->projectDir);
        $total = @disk_total_space($this->projectDir);

        if (!\is_float($free) && !\is_int($free) || !\is_float($total) && !\is_int($total) || $total <= 0) {
            return null;
        }

        return ['free' => $this->formatBytes((int) $free), 'used' => (int) round((1 - ($free / $total)) * 100)];
    }

    private function migrationStatus(): string
    {
        $available = $this->countMigrationFiles($this->projectDir.'/migrations');
        $executed = $this->executedMigrationCount();

        if (null === $available && null === $executed) {
            return '-';
        }

        $available ??= $executed ?? 0;
        $executed ??= 0;

        return $executed >= $available
            ? \sprintf('%d/%d %s', $executed, $available, $available > 0 ? '✓' : '')
            : \sprintf('%d/%d', $executed, $available);
    }

    private function executedMigrationCount(): ?int
    {
        try {
            if (!$this->tableExists('doctrine_migration_versions')) {
                return null;
            }

            return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * One query on the table's name: the schema manager lists every table in four queries, and a host that boots the
     * kernel for each request (php-fpm, php -S) would pay that on every page that shows the system block.
     */
    private function tableExists(string $table): bool
    {
        if (isset($this->tables[$table])) {
            return $this->tables[$table];
        }
        $platform = $this->connection->getDatabasePlatform();
        $sql = match (true) {
            $platform instanceof PostgreSQLPlatform => 'SELECT CASE WHEN to_regclass(?) IS NULL THEN 0 ELSE 1 END',
            $platform instanceof AbstractMySQLPlatform => 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            $platform instanceof SQLitePlatform => "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?",
            default => null,
        };
        $found = null === $sql
            ? $this->connection->createSchemaManager()->tablesExist([$table])
            : is_numeric($count = $this->connection->fetchOne($sql, [$table])) && (int) $count > 0;

        return $this->tables[$table] = $found;
    }

    private function countMigrationFiles(string $path): ?int
    {
        if (!is_dir($path)) {
            return null;
        }

        $count = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile() && 'php' === $file->getExtension()) {
                ++$count;
            }
        }

        return $count;
    }

    private function directorySize(string $path): int
    {
        if (!is_dir($path)) {
            return 0;
        }

        $size = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $size += $file->getSize();
            }
        }

        return $size;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = min((int) floor(log($bytes, 1024)), \count($units) - 1);
        $value = $bytes / (1024 ** $power);

        return \sprintf(0 === $power ? '%.0f %s' : '%.1f %s', $value, $units[$power]);
    }
}
