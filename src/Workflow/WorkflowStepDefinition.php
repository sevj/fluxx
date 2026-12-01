<?php

declare(strict_types=1);

namespace Fluxx\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Check\CheckStepInterface;
use Fluxx\Workflow\Loop\WorkflowLoopConfiguration;
use Fluxx\Workflow\Poll\WorkflowPollConfiguration;
use Fluxx\Workflow\Retry\WorkflowRetryPolicy;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\JoinStep;
use Fluxx\Workflow\Step\LoopStep;
use Fluxx\Workflow\Step\WorkflowStepIdempotence;

final readonly class WorkflowStepDefinition
{
    /**
     * @param list<string> $dependsOn
     * @param list<string> $rateLimiters services tagged `rate_limiter` checked before each run of the step ("crm",
     *                                   "signalbox.loopline.*"): one reached, the step waits until it can go
     */
    public function __construct(
        private string $code,
        private string $name,
        private WorkflowStepType|string $type,
        private ExecutableWorkflowStepInterface $handler,
        private array $dependsOn = [],
        private ?WorkflowStepIdempotence $idempotence = null,
        private ?WorkflowRetryPolicy $retryPolicy = null,
        private ?int $chunkSize = null,
        private array $reads = [],
        private bool $transactional = true,
        private ?int $concurrency = null,
        private ?WorkflowLoopConfiguration $loop = null,
        private ?WorkflowPollConfiguration $poll = null,
        private array $rateLimiters = [],
    ) {
        if (WorkflowStepType::Check === $this->typeEnum() && !$handler instanceof CheckStepInterface) {
            throw new \InvalidArgumentException(\sprintf('Check step "%s" needs a handler implementing %s.', $code, CheckStepInterface::class));
        }

        // A cache hit would reuse an old outcome instead of checking the target system again.
        if (WorkflowStepType::Check === $this->typeEnum() && null !== $idempotence) {
            throw new \InvalidArgumentException(\sprintf('Check step "%s" cannot be idempotent.', $code));
        }

        if (null !== $concurrency && $concurrency < 1) {
            throw new \InvalidArgumentException(\sprintf('Step "%s" concurrency must be positive.', $code));
        }

        if ((WorkflowStepType::Loop === $this->typeEnum()) !== (null !== $loop)) {
            throw new \InvalidArgumentException(\sprintf('Step "%s" needs a loop configuration exactly when it is a loop: use WorkflowStepDefinition::loop().', $code));
        }

        if ((WorkflowStepType::Poll === $this->typeEnum()) !== (null !== $poll)) {
            throw new \InvalidArgumentException(\sprintf('Step "%s" needs a poll configuration exactly when it is a polling step: use WorkflowStepDefinition::poll().', $code));
        }

        // A cache hit would reuse an old answer instead of asking again.
        if (null !== $poll && null !== $idempotence) {
            throw new \InvalidArgumentException(\sprintf('Polling step "%s" cannot be idempotent.', $code));
        }
    }

    /**
     * Node that repeats its inner steps, one iteration per batch, until its first inner step,
     * the driver, returns LoopControl::done(). The rest of the graph sees it as one step.
     *
     * With $output, the records that inner step produces in every iteration add up, and the steps after the loop read
     * them by naming the loop in their `reads`, batch 1 first. Keep them small: a summary, not the data.
     *
     * @param list<self>   $steps     inner steps: one root (the driver), one terminal step
     * @param list<string> $dependsOn
     */
    public static function loop(
        string $code,
        string $name,
        array $steps,
        int $maxIterations,
        array $dependsOn = [],
        int $maxInFlight = 1,
        bool $pruneCompletedIterations = false,
        ?string $output = null,
    ): self {
        return new self(
            code: $code,
            name: $name,
            type: WorkflowStepType::Loop,
            handler: new LoopStep($code, $name),
            dependsOn: $dependsOn,
            loop: new WorkflowLoopConfiguration($steps, $maxIterations, $maxInFlight, $pruneCompletedIterations, $output),
        );
    }

    /**
     * Step asked again every $everySeconds until it returns PollOutcome::ready(), for at most
     * $timeoutSeconds from its first attempt. It waits as `waiting`, not `retrying`.
     *
     * @param list<string> $dependsOn
     * @param list<string> $reads
     * @param list<string> $rateLimiters
     */
    public static function poll(
        string $code,
        string $name,
        ExecutableWorkflowStepInterface $handler,
        int $everySeconds,
        int $timeoutSeconds,
        array $dependsOn = [],
        ?WorkflowRetryPolicy $retryPolicy = null,
        array $reads = [],
        array $rateLimiters = [],
    ): self {
        return new self(
            code: $code,
            name: $name,
            type: WorkflowStepType::Poll,
            handler: $handler,
            dependsOn: $dependsOn,
            retryPolicy: $retryPolicy,
            reads: $reads,
            poll: new WorkflowPollConfiguration($everySeconds, $timeoutSeconds),
            rateLimiters: $rateLimiters,
        );
    }

    /**
     * Virtual step that does no work: it only joins several branches, so that
     * what follows starts once they have all completed.
     *
     * With $forwardRecords, the records its branches send it flow on to the steps after it, merged in
     * the order of the branches; otherwise it loads no input and produces no records.
     *
     * @param list<string> $dependsOn
     */
    public static function join(string $code, string $name, array $dependsOn, bool $forwardRecords = false): self
    {
        return new self($code, $name, WorkflowStepType::Join, new JoinStep($code, $name, $forwardRecords), $dependsOn);
    }

    /**
     * Whether this join passes the records of its branches on.
     */
    public function forwardsRecords(): bool
    {
        return $this->handler instanceof JoinStep && $this->handler->forwardsRecords();
    }

    public function code(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function type(): string
    {
        return $this->type instanceof WorkflowStepType ? $this->type->value : $this->type;
    }

    public function typeEnum(): ?WorkflowStepType
    {
        return $this->type instanceof WorkflowStepType ? $this->type : WorkflowStepType::tryFrom($this->type);
    }

    public function handler(): ExecutableWorkflowStepInterface
    {
        return $this->handler;
    }

    /**
     * @return list<string>
     */
    public function dependsOn(): array
    {
        return $this->dependsOn;
    }

    public function isRoot(): bool
    {
        return [] === $this->dependsOn;
    }

    public function idempotence(): ?WorkflowStepIdempotence
    {
        return $this->idempotence;
    }

    public function retryPolicy(): ?WorkflowRetryPolicy
    {
        return $this->retryPolicy;
    }

    public function chunkSize(): ?int
    {
        return $this->chunkSize;
    }

    /**
     * Whether the handler runs in the transaction that saves the outcome of the step,
     * so that its writes are rolled back when it fails.
     */
    public function transactional(): bool
    {
        return $this->transactional;
    }

    /**
     * Ancestor steps whose output this step reads with
     * WorkflowStepInput::recordsFromAncestor().
     *
     * @return list<string>
     */
    public function reads(): array
    {
        return $this->reads;
    }

    /**
     * Inside a loop: how many iterations may run this step at once. 1 runs them in order;
     * null leaves it to the loop's max in flight.
     */
    public function concurrency(): ?int
    {
        return $this->concurrency;
    }

    public function loopConfiguration(): ?WorkflowLoopConfiguration
    {
        return $this->loop;
    }

    public function isLoop(): bool
    {
        return null !== $this->loop;
    }

    public function pollConfiguration(): ?WorkflowPollConfiguration
    {
        return $this->poll;
    }

    /**
     * @return list<string>
     */
    public function rateLimiters(): array
    {
        return $this->rateLimiters;
    }
}
