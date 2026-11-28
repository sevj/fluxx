<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use Fluxx\Entity\WorkflowRun;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * Fluxx's real translations, routes written as "/route?query", and a user with or without FLUXX_VIEW.
 */
trait SuitePageDoubles
{
    private static function translator(string $locale = 'en'): Translator
    {
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__.'/../../translations/fluxx.'.$locale.'.yaml', $locale, 'fluxx');

        return $translator;
    }

    private function urls(): UrlGeneratorInterface
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(
            static fn (string $name, array $parameters = []): string => '/'.$name.([] === $parameters ? '' : '?'.http_build_query($parameters)),
        );

        return $urls;
    }

    private function viewer(bool $granted = true): AuthorizationCheckerInterface
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => $granted && 'FLUXX_VIEW' === $attribute,
        );

        return $authorization;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private static function workflowRun(string $runId, string $workflow = 'catalog_sync', string $trigger = 'cron', array $metadata = [], ?string $batchId = null): WorkflowRun
    {
        return new WorkflowRun($runId, $workflow, 'erp', 'shop', $trigger, $batchId, $metadata);
    }
}
