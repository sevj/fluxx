<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Link;

use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\LinkedStepInterface;
use Fluxx\Workflow\Step\RateLimitedStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Link\LinkKind;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The step "call a partner": its work gets the partner's Signalbox client, already authenticated, and every
 * call is recorded by Signalbox with this step as its cause. The workflow that uses it declares that it calls
 * "signalbox:client:<client>". Before it runs, the client's limits in Signalbox (`signalbox.<client>.*`) are
 * checked: one reached, the step waits instead of calling.
 *
 *     new PartnerCallStep('push_stock', 'loopline', $looplineClient, static function (HttpClientInterface $crm, WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult { … })
 *
 * @experimental like switchyard-contracts' Link
 */
final readonly class PartnerCallStep implements ExecutableWorkflowStepInterface, LinkedStepInterface, RateLimitedStepInterface
{
    /**
     * @param \Closure(HttpClientInterface, WorkflowContext, WorkflowStepInput): WorkflowStepResult $work
     */
    public function __construct(
        private string $code,
        private string $client,
        private HttpClientInterface $http,
        private \Closure $work,
        private ?string $name = null,
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $client)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not the name of a Signalbox client.', $client));
        }
    }

    public static function staticCode(): string
    {
        return 'partner_call';
    }

    public function code(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->name ?? \sprintf('Call %s', $this->client);
    }

    public function client(): string
    {
        return $this->client;
    }

    public function rateLimiters(): array
    {
        return ['signalbox.'.$this->client.'.*'];
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        return ($this->work)($this->http, $context, $input);
    }

    public function linkTargets(): iterable
    {
        yield [LinkEnd::fromString('signalbox:client:'.$this->client), LinkKind::Calls];
    }
}
