<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow\Error;

use Fluxx\Workflow\Error\BusinessWorkflowException;
use Fluxx\Workflow\Error\WorkflowErrorCategory;
use Fluxx\Workflow\Error\WorkflowErrorInterface;
use Fluxx\Workflow\Error\WorkflowErrorPayloadFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WorkflowErrorPayloadFactoryTest extends TestCase
{
    #[Test]
    public function itClassifiesUnknownThrowablesAsTechnical(): void
    {
        $payload = $this->factory()->fromThrowable(new \RuntimeException('boom'));

        self::assertSame('technical', $payload['category']);
        self::assertSame('boom', $payload['message']);
        self::assertSame(\RuntimeException::class, $payload['class']);
    }

    #[Test]
    public function itPreservesBusinessErrorMetadata(): void
    {
        $payload = $this->factory()->fromThrowable(new BusinessWorkflowException(
            message: 'invalid record',
            workflowErrorCode: 'CONTACT_INVALID',
            context: ['record_id' => '42'],
        ));

        self::assertSame('business', $payload['category']);
        self::assertSame('CONTACT_INVALID', $payload['code']);
        self::assertSame(['record_id' => '42'], $payload['context']);
    }

    #[Test]
    public function itClassifiesInvalidArgumentAsBusinessByDefault(): void
    {
        $payload = $this->factory()->fromThrowable(new \InvalidArgumentException('record is invalid'));

        self::assertSame('business', $payload['category']);
    }

    #[Test]
    public function itClassifiesASubclassOfAConfiguredBusinessExceptionAsBusiness(): void
    {
        $payload = $this->factory()->fromThrowable(new class extends \LogicException {
            // classless subclass of a configured business exception.
        });

        self::assertSame('business', $payload['category']);
        self::assertStringContainsString('@anonymous', $payload['class']);
    }

    #[Test]
    public function itTreatsABusinessExceptionAsTechnicalWhenAutoClassificationIsDisabled(): void
    {
        $payload = $this->factory(enabled: false)->fromThrowable(new \InvalidArgumentException('record is invalid'));

        self::assertSame('technical', $payload['category']);
    }

    #[Test]
    public function itKeepsAnExplicitTechnicalWorkflowErrorEvenWhenTheClassIsConfiguredBusiness(): void
    {
        $payload = $this->factory()->fromThrowable(new FixedCategoryError(
            new \InvalidArgumentException('record is invalid'),
            WorkflowErrorCategory::Technical,
        ));

        self::assertSame('technical', $payload['category']);
    }

    #[Test]
    public function itSupportsCustomBusinessExceptionClasses(): void
    {
        $payload = $this->factory(classes: [\RuntimeException::class])->fromThrowable(new \RuntimeException('boom'));

        self::assertSame('business', $payload['category']);
    }

    #[Test]
    public function itIgnoresAConfiguredClassThatDoesNotExist(): void
    {
        $payload = $this->factory(classes: ['Fully\Inexistent\FantasyException'])->fromThrowable(new \RuntimeException('boom'));

        self::assertSame('technical', $payload['category']);
    }

    /**
     * @param list<class-string> $classes
     */
    private function factory(bool $enabled = true, array $classes = ['InvalidArgumentException', 'LogicException', 'DomainException', 'OutOfBoundsException']): WorkflowErrorPayloadFactory
    {
        return new WorkflowErrorPayloadFactory($enabled, $classes);
    }
}

final class FixedCategoryError extends \InvalidArgumentException implements WorkflowErrorInterface
{
    public function __construct(\InvalidArgumentException $previous, private readonly WorkflowErrorCategory $category)
    {
        parent::__construct($previous->getMessage(), 0, $previous);
    }

    public function workflowErrorCategory(): WorkflowErrorCategory
    {
        return $this->category;
    }

    public function workflowErrorCode(): ?string
    {
        return null;
    }

    public function workflowErrorContext(): array
    {
        return [];
    }
}
