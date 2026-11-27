<?php

declare(strict_types=1);

namespace Fluxx\Ui;

final readonly class WorkflowStepDefinitionView
{
    /**
     * @param list<string> $dependsOn
     * @param list<string> $reads
     */
    public function __construct(
        private string $type,
        private string $typeLabel,
        private string $typeTone,
        private ?string $typeToneStyle,
        private string $code,
        private string $name,
        private array $dependsOn,
        private int $level,
        private array $reads = [],
        private ?WorkflowLoopView $loop = null,
        private ?int $pollEverySeconds = null,
        private ?int $pollTimeoutSeconds = null,
        private ?int $concurrency = null,
    ) {
    }

    /**
     * For a loop: its parameters and the graph of its inner steps.
     */
    public function loop(): ?WorkflowLoopView
    {
        return $this->loop;
    }

    public function isPoll(): bool
    {
        return $this->pollEverySeconds !== null;
    }

    public function pollEverySeconds(): ?int
    {
        return $this->pollEverySeconds;
    }

    public function pollTimeoutSeconds(): ?int
    {
        return $this->pollTimeoutSeconds;
    }

    /**
     * Inside a loop: how many iterations may run this step at once.
     */
    public function concurrency(): ?int
    {
        return $this->concurrency;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function code(): string
    {
        return $this->code;
    }

    public function typeLabel(): string
    {
        return $this->typeLabel;
    }

    public function typeTone(): string
    {
        return $this->typeTone;
    }

    public function typeToneStyle(): ?string
    {
        return $this->typeToneStyle;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function dependsOn(): array
    {
        return $this->dependsOn;
    }

    /**
     * @return list<string>
     */
    public function reads(): array
    {
        return $this->reads;
    }

    public function level(): int
    {
        return $this->level;
    }
}
