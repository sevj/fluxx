<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Ui\SystemHealth;
use Switchyard\Kit\Health\HealthFact;
use Switchyard\Kit\Health\ProductHealthDetailsProviderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What Fluxx's block of the suite's general page shows next to its checks: its workers and its queue in the
 * head, then the facts its health page showed (versions, storage, migrations) and how long reading them took.
 * Fluxx has no HTTP probe.
 */
final readonly class FluxxHealthDetails implements ProductHealthDetailsProviderInterface
{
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
        $start = microtime(true);
        $health = $this->health->current();
        $took = (int) round((microtime(true) - $start) * 1000);

        $facts = [];
        foreach ($health->facts() as $fact) {
            $facts[] = new HealthFact(
                $this->translator->trans($fact->labelKey(), [], 'fluxx'),
                null === $fact->wording() ? $fact->value() : $fact->wording()->trans($this->translator),
            );
        }
        $facts[] = new HealthFact($this->translator->trans('system_health.fact_read_in', [], 'fluxx'), $took.' ms');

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
