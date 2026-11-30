<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard\Inbound;

use Fluxx\Switchyard\Inbound\InboundReceptions;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Step\WorkflowStepInput;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InboundReceptionsTest extends TestCase
{
    #[Test]
    public function theReadingStepTakesABatchOfReceptionsForTheRunAsRecordsWithoutTheirContent(): void
    {
        $feed = new FakeReceptionFeed();
        foreach (['r1', 'r2', 'r3'] as $id) {
            $feed->receive('price_lists', $id, 'sku;price');
        }
        $receptions = new InboundReceptions([$feed]);

        $result = $receptions->read('price_lists', limit: 2)->execute(self::context('run-1'), new WorkflowStepInput());

        self::assertSame(2, $result->processedCount());
        self::assertSame(['r1', 'r2'], array_column($result->records(), 'reception'));
        self::assertSame([
            'reception' => 'r1',
            'source' => 'price_lists',
            'received_at' => '2026-11-29T10:00:00+00:00',
            'reference' => 'tollbooth:reception:r1',
            'external_id' => null,
            'content_type' => null,
            'size' => null,
            'metadata' => ['name' => 'r1.csv'],
        ], $result->records()[0]);
        self::assertSame(['source' => 'price_lists', 'receptions' => 2], $result->metadata());
        self::assertSame('fluxx:run:run-1', $feed->held['r1']);
        self::assertSame('', $feed->held['r3'], 'beyond the limit, it waits for the next run');
    }

    #[Test]
    public function aStepOpensTheContentOfWhatItsRunHoldsAndRejectsWhatItCannotUse(): void
    {
        $feed = new FakeReceptionFeed();
        $feed->receive('price_lists', 'r1', 'sku;price');
        $feed->receive('price_lists', 'r2', '%PDF');
        $receptions = new InboundReceptions([$feed]);
        $records = $receptions->read('price_lists')->execute(self::context('run-1'), new WorkflowStepInput())->records();

        $stream = $receptions->open(self::context('run-1'), $records[0]);
        self::assertSame('sku;price', stream_get_contents($stream));
        fclose($stream);

        $receptions->reject(self::context('run-1'), $records[1], 'not a CSV');
        self::assertSame(['r2' => 'failed: not a CSV'], $feed->settled);

        $receptions->finish('run-1', true);
        self::assertSame(['r2' => 'failed: not a CSV', 'r1' => 'handled'], $feed->settled, 'the rejected one stays failed');
    }

    #[Test]
    public function aRetriedStepGivesBackWhatItTookBeforeClaimingAgain(): void
    {
        $feed = new FakeReceptionFeed();
        $feed->receive('price_lists', 'r1', 'a');
        $receptions = new InboundReceptions([$feed]);
        $step = $receptions->read('price_lists');

        $step->execute(self::context('run-1'), new WorkflowStepInput());
        $again = $step->execute(self::context('run-1'), new WorkflowStepInput());

        self::assertSame(['r1'], array_column($again->records(), 'reception'), 'nothing held unread at the end of the run');
        self::assertSame(['release fluxx:run:run-1', 'claim price_lists fluxx:run:run-1', 'release fluxx:run:run-1', 'claim price_lists fluxx:run:run-1'], $feed->calls);
    }

    #[Test]
    public function anUnknownSourceSaysWhatCanBeRead(): void
    {
        $this->expectExceptionMessage('No installed product offers the source "orders" to read in batches (known: price_lists). Is it marked "pull: true"?');

        (new InboundReceptions([new FakeReceptionFeed()]))->read('orders')->execute(self::context('run-1'), new WorkflowStepInput());
    }

    #[Test]
    public function withoutAnInboundProductTheStepSaysWhatToInstall(): void
    {
        $this->expectExceptionMessage('install Tollbooth and mark the source "pull: true"');

        (new InboundReceptions())->read('orders')->execute(self::context('run-1'), new WorkflowStepInput());
    }

    #[Test]
    public function aLeaseIsADuration(): void
    {
        $this->expectExceptionMessage('"soon" is not a lease');

        (new InboundReceptions([new FakeReceptionFeed()]))->read('price_lists', lease: 'soon')->execute(self::context('run-1'), new WorkflowStepInput());
    }

    private static function context(string $runId): WorkflowContext
    {
        return new WorkflowContext('price_lists_import', 'Price lists import', 'Supplier', 'Shop', $runId);
    }
}
