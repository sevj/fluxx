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
 * Fluxx's checks in its block of the suite's general page (switchyard-kit), then its findings as checks of
 * their own: worth a look (warning) or for information. Each leads to the runtime screen, where workers and
 * locks are handled.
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
        $url = $this->urls->generate('fluxx_runtime_index');
        $health = $this->health->current();

        foreach ($health->checks() as $check) {
            yield new HealthCheck(
                substr($check->labelKey(), \strlen('system_health.check_')),
                $this->translator->trans($check->labelKey(), [], 'fluxx'),
                match ($check->state()) {
                    'critical' => HealthStatus::Critical,
                    'warning' => HealthStatus::Warning,
                    default => HealthStatus::Ok,
                },
                $this->text($check->detail()),
                $url,
            );
        }

        // A finding explains a check (the checks already carry the status): worth a look, or for information.
        foreach ($health->findings() as $index => $finding) {
            yield new HealthCheck(
                'finding.'.($index + 1),
                $this->text($finding->title()),
                'healthy' === $finding->state() ? HealthStatus::Info : HealthStatus::Warning,
                $this->text($finding->message()),
                $url,
            );
        }
    }

    private function text(string|TranslatableInterface $text): string
    {
        return $text instanceof TranslatableInterface ? $text->trans($this->translator) : $text;
    }
}
