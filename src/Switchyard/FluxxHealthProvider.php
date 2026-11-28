<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Ui\SystemHealth;
use Switchyard\Kit\Health\HealthCheck;
use Switchyard\Kit\Health\HealthCheckProviderInterface;
use Switchyard\Kit\Health\HealthStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fluxx's system health checks on the suite's health page (switchyard-kit).
 */
final readonly class FluxxHealthProvider implements HealthCheckProviderInterface
{
    public function __construct(
        private SystemHealth $health,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function product(): string
    {
        return 'fluxx';
    }

    public function checks(): iterable
    {
        $url = $this->urls->generate('fluxx_system_health');

        foreach ($this->health->current()->checks() as $check) {
            $detail = $check->detail();

            yield new HealthCheck(
                substr($check->labelKey(), \strlen('system_health.check_')),
                $this->translator->trans($check->labelKey(), [], 'fluxx'),
                match ($check->state()) {
                    'critical' => HealthStatus::Critical,
                    'warning' => HealthStatus::Warning,
                    default => HealthStatus::Ok,
                },
                $detail instanceof TranslatableInterface ? $detail->trans($this->translator) : $detail,
                $url,
            );
        }
    }
}
