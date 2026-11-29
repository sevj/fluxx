<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Error;

use Switchyard\Contracts\Failure\CategorizedFailure;

final class WorkflowErrorPayloadFactory
{
    /**
     * @param list<class-string> $businessExceptionClasses
     */
    public function __construct(
        private bool $autoBusinessClassification = true,
        private array $businessExceptionClasses = ['InvalidArgumentException', 'LogicException', 'DomainException', 'OutOfBoundsException'],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function fromThrowable(\Throwable $throwable): array
    {
        $category = WorkflowErrorCategory::Technical;
        $errorCode = null;
        $context = [];

        $categorized = self::categorized($throwable);

        if ($throwable instanceof WorkflowErrorInterface) {
            $category = $throwable->workflowErrorCategory();
            $errorCode = $throwable->workflowErrorCode();
            $context = $throwable->workflowErrorContext();
        } elseif (null !== $categorized) {
            $category = $categorized->isBusinessFailure() ? WorkflowErrorCategory::Business : WorkflowErrorCategory::Technical;
        } elseif ($this->autoBusinessClassification && $this->isBusinessThrowable($throwable)) {
            $category = WorkflowErrorCategory::Business;
        }

        return [
            'category' => $category->value,
            'class' => $throwable::class,
            'message' => $throwable->getMessage(),
            'code' => $errorCode,
            'context' => $context,
            'occurred_at' => (new \DateTimeImmutable())->format(\DATE_ATOM),
        ];
    }

    /**
     * The error, or one it wraps, that says itself whether retrying can help (switchyard-contracts'
     * CategorizedFailure: Signalbox's refused partner calls). Without switchyard-contracts, none is.
     */
    private static function categorized(\Throwable $throwable): ?CategorizedFailure
    {
        for ($error = $throwable; null !== $error; $error = $error->getPrevious()) {
            if ($error instanceof CategorizedFailure) {
                return $error;
            }
        }

        return null;
    }

    private function isBusinessThrowable(\Throwable $throwable): bool
    {
        foreach ($this->businessExceptionClasses as $class) {
            if (is_a($throwable, $class, true)) {
                return true;
            }
        }

        return false;
    }
}
