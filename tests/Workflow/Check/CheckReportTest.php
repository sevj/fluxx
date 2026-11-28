<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow\Check;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Check\CheckOutcome;
use Fluxx\Workflow\Check\CheckReport;
use Fluxx\Workflow\Check\CheckResult;
use Fluxx\Workflow\Check\CheckStepInterface;
use Fluxx\Workflow\Report\StepReport;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepIdempotence;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CheckReportTest extends TestCase
{
    #[Test]
    public function samplesTruncatedTo20(): void
    {
        $samples = array_map(static fn (int $i): string => 'key-'.$i, range(1, 35));

        $result = new CheckResult('No duplicate', CheckOutcome::Deviation, '0', '35', $samples);

        self::assertCount(20, $result->samples);
        self::assertSame('key-20', $result->samples[19]);
        self::assertCount(20, CheckResult::fromArray(['samples' => $samples] + $result->toArray())->samples);
    }

    #[Test]
    public function checkReportRoundTrips(): void
    {
        $report = (new CheckReport())
            ->add(new CheckResult('Companies present', CheckOutcome::Ok, '12', '12'))
            ->add(new CheckResult('Main role set', CheckOutcome::Deviation, '4', '3', ['c-9']));

        $array = $report->toArray();

        self::assertSame(1, $array['v']);
        self::assertSame('check', $array['kind']);
        self::assertEquals($report, CheckReport::fromArray($array));
        self::assertSame($array, CheckReport::fromArray($array)->toArray());
    }

    #[Test]
    public function deviationsListTheResultsOutOfBounds(): void
    {
        $report = (new CheckReport())
            ->add(new CheckResult('a', CheckOutcome::Ok))
            ->add(new CheckResult('b', CheckOutcome::Deviation))
            ->add(new CheckResult('c', CheckOutcome::Deviation))
            ->add(new CheckResult('d', CheckOutcome::Ok));

        self::assertSame(['b', 'c'], array_map(static fn (CheckResult $r): string => $r->name, $report->deviations()));
    }

    #[Test]
    public function addDoesNotMutateTheOriginal(): void
    {
        $base = new CheckReport();
        $base->add(new CheckResult('a', CheckOutcome::Ok));

        self::assertSame([], $base->results());
    }

    #[Test]
    public function aStepReportIsNotReadAsACheckReport(): void
    {
        $stepReport = StepReport::objects('Contacts')->toArray();

        self::assertSame('step', $stepReport['kind']);
        self::assertNull(CheckReport::fromStored($stepReport));
        self::assertNull(CheckReport::fromStored(null));

        $this->expectException(\InvalidArgumentException::class);
        CheckReport::fromArray($stepReport);
    }

    #[Test]
    public function aCheckReportIsNotReadAsAStepReport(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        StepReport::fromArray((new CheckReport())->toArray());
    }

    #[Test]
    public function aStepReportStoredWithoutKindIsStillRead(): void
    {
        $legacy = StepReport::objects('Contacts')->read(2)->toArray();
        unset($legacy['kind']);

        self::assertSame(2, StepReport::fromArray($legacy)->toArray()['objects'][0]['read']);
    }

    #[Test]
    public function invalidStoredChecksAreRejected(): void
    {
        foreach ([
            ['v' => 2, 'kind' => 'check', 'checks' => []],
            ['v' => 1, 'kind' => 'check'],
            ['v' => 1, 'kind' => 'check', 'checks' => [['name' => 'a', 'outcome' => 'ok', 'hint' => ['x']]]],
            ['v' => 1, 'kind' => 'check', 'checks' => [['name' => 'a', 'severity' => 'warning', 'outcome' => 'maybe']]],
            ['v' => 1, 'kind' => 'check', 'checks' => [['name' => 'a', 'severity' => 'warning', 'outcome' => 'ok', 'samples' => [['nested']]]]],
            ['v' => 1, 'kind' => 'check', 'checks' => [['name' => 'a', 'severity' => 'warning', 'outcome' => 'ok', 'samples' => 'k-1']]],
        ] as $data) {
            try {
                CheckReport::fromArray($data);
                self::fail('Expected the stored check report to be rejected.');
            } catch (\InvalidArgumentException) {
            }
        }

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function subjectAndHintRoundTripAndALegacySeverityIsIgnored(): void
    {
        $result = new CheckResult('Pipeline', CheckOutcome::Deviation, '0', '22', ['g-1'], subject: 'Grants', hint: 'Rule R-24 does not cover them.');

        self::assertEquals($result, CheckResult::fromArray($result->toArray()));
        self::assertNull(CheckResult::fromArray(['name' => 'a', 'severity' => 'blocking', 'outcome' => 'ok'])->subject);
    }

    #[Test]
    public function aResultCannotCarryBothReports(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new WorkflowStepResult(report: StepReport::objects('Contacts'), checkReport: new CheckReport());
    }

    #[Test]
    public function aCheckStepNeedsACheckHandler(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new WorkflowStepDefinition('verify', 'Verify', WorkflowStepType::Check, $this->createStub(ExecutableWorkflowStepInterface::class));
    }

    #[Test]
    public function integerSamplesAreKeptAsStrings(): void
    {
        $result = new CheckResult('No duplicate', CheckOutcome::Deviation, '0', '2', [1042, 1043.5, 'k-3']);
        $report = (new CheckReport())->add($result);

        self::assertSame(['1042', '1043.5', 'k-3'], $result->samples);
        self::assertSame(['1042', '1043.5', 'k-3'], CheckReport::fromArray(json_decode(json_encode($report->toArray(), \JSON_THROW_ON_ERROR), true))->results()[0]->samples);
        self::assertSame(['7'], CheckReport::fromArray(['v' => 1, 'kind' => 'check', 'checks' => [['name' => 'a', 'severity' => 'warning', 'outcome' => 'deviation', 'samples' => [7]]]])->results()[0]->samples);
    }

    #[Test]
    public function aReportOnlyHoldsCheckResults(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CheckReport([['name' => 'a']]);
    }

    #[Test]
    public function aCheckStepCannotBeIdempotent(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new WorkflowStepDefinition('verify', 'Verify', WorkflowStepType::Check, $this->createStub(CheckStepInterface::class), idempotence: new WorkflowStepIdempotence());
    }
}
