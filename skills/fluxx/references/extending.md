# Extending Fluxx

Hooks an application may add on top of workflows. Most applications need none of them.

## Run report sections

A workflow with `report: new WorkflowReportConfiguration(sections: [StockReportSection::class])` adds the section's lines to the report of every completed run. A section is a service implementing `Fluxx\Workflow\Report\RunReportSectionInterface` (autoconfigured):

```php
use Fluxx\Entity\WorkflowRun;
use Fluxx\Workflow\Report\ReportSection;
use Fluxx\Workflow\Report\RunReportSectionInterface;

final readonly class StockReportSection implements RunReportSectionInterface
{
    public function __construct(private StockRepository $stock)
    {
    }

    public function build(WorkflowRun $run): ReportSection
    {
        return new ReportSection('Stock after the run', [
            ['label' => 'Products out of stock', 'detail' => (string) $this->stock->countOutOfStock(), 'status' => null],
        ]);
    }
}
```

A section that throws shows as unavailable; the report is still saved.

## Live progress of a long step

Inject `Fluxx\Workflow\Progress\StepProgressReporterInterface` in a step handler (or a service it calls) and call `report($done, $total, 'contacts')` as work advances. The active runs page shows the latest value, whichever worker runs the step. Calls are throttled, and ignored outside a running step.

## Custom step types

To show a domain-specific step type in the UI, implement `Fluxx\StepType\StepTypeProviderInterface::stepTypes()` and return `new StepTypeDefinition('enrich', 'Enrich', tone: 'custom')`. Use that string as the `type` of a `WorkflowStepDefinition`. Tag the provider `fluxx.step_type_provider`: Fluxx's autoconfiguration rules cover only its own services.

```yaml
services:
    _instanceof:
        Fluxx\StepType\StepTypeProviderInterface:
            tags: ['fluxx.step_type_provider']
```

## Declaring what a step reaches (Switchyard yard plan)

With switchyard-contracts installed, the suite draws the links between products, partners and systems. Fluxx's `PartnerCallStep`, `FileDropStep` and `InboundReceptions::read()` declare theirs. A step of your own can declare its own in one of two ways:

- Implement `Fluxx\Workflow\Step\LinkedStepInterface::linkTargets()`. It yields `[LinkEnd, LinkKind]` pairs, for example `[LinkEnd::partner('crm'), LinkKind::Calls]`.
- Put switchyard-contracts' `#[Switchyard\Contracts\Link\Attribute\Link(to: 'partner:crm', kind: LinkKind::Calls)]` on the handler class.

Every workflow using the step then declares the link, without running anything. This API is `@experimental`, like the contracts it uses.

## What the other products do with Fluxx, without code

With switchyard-contracts installed:

- **Headway** lists every workflow as a schedulable target `fluxx.workflow.<code>`. Its runs start with the trigger `headway` and pass their parameters in `metadata['parameters']`. Headway also runs Fluxx's maintenance tasks.
- **Flagman** receives these alert types:
  - `fluxx.run.failed` and `fluxx.run.partially_failed`, as events whose subject is the workflow;
  - `fluxx.worker.none` and `fluxx.run.stuck`, as states.
- **Tollbooth**: an API call that starts a run is recorded as the run's cause, and the call's page links to the run. A source with `workflow: <code>` starts a run per reception.
- **Signalbox**: its calls made from a step are recorded with the step as their cause. A held call (quota) makes the step wait instead of failing.

The `switchyard` skill covers installing and wiring these products.

## Record mappers

`Fluxx\Workflow\Step\TransformerStepAbstract` and `Fluxx\Mapper\MapperInterface` (tag `fluxx.mapper`) are an older way to chain string mappers in a transform step. Prefer plain PHP in a step handler: it is easier to test and to read.
