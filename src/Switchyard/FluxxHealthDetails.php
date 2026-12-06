<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Ui\SystemHealth;
use Switchyard\Kit\Health\HealthFact;
use Switchyard\Kit\Health\ProductHealthDetailsProviderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What Fluxx's block of the suite's general page shows next to its checks: its workers and its queue in the
 * head, then the facts that are its own (its migrations). What every product shares (PHP, Symfony, the
 * environment, the database, the disk) is in the suite's block of the page. Fluxx has no HTTP probe.
 */
final readonly class FluxxHealthDetails implements ProductHealthDetailsProviderInterface
{
    /** Shown once for the whole suite, in its own block. */
    private const array SHARED = [
        'system_health.fact_php',
        'system_health.fact_symfony',
        'system_health.fact_environment',
        'system_health.fact_opcache',
        'system_health.fact_db_size',
        'system_health.fact_cache',
        'system_health.fact_logs',
        'system_health.fact_disk',
    ];

    public function __construct(
        private SystemHealth $health,
        private TranslatorInterface $translator,
    ) {
    }

    public function product(): string
    {
        return 'fluxx';
    }

    public function headline(): array
    {
        $summary = $this->health->current()->summary();

        return [
            $this->translator->trans('system_health.headline.workers', ['%count%' => self::int($summary['consumerCount'] ?? 0)], 'fluxx'),
            $this->translator->trans('system_health.headline.backlog', ['%count%' => self::int($summary['backlogCount'] ?? 0)], 'fluxx'),
        ];
    }

    public function facts(): array
    {
        $facts = [];
        // The suite shows the shared facts once for every product: they are not even worked out here.
        foreach ($this->health->current()->factsWithout(self::SHARED) as $fact) {
            $facts[] = new HealthFact(
                $this->translator->trans($fact->labelKey(), [], 'fluxx'),
                null === $fact->wording() ? $fact->value() : $fact->wording()->trans($this->translator),
            );
        }

        return $facts;
    }

    public function probes(): array
    {
        return [];
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
