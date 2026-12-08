<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Mcp;

use Fluxx\Entity\WorkflowRun;

/**
 * What an agent reads of a run, wherever it lists one: no payload, no launch parameter.
 *
 * @internal
 */
final class RunFacts
{
    /**
     * @return array<string, mixed>
     */
    public static function of(WorkflowRun $run): array
    {
        $error = $run->errorPayload();

        return [
            'reference' => 'fluxx:run:'.$run->runId(),
            'run_id' => $run->runId(),
            'workflow' => $run->workflowName(),
            'status' => $run->status()->value,
            'trigger' => $run->trigger(),
            'source' => $run->sourceSystem(),
            'target' => $run->targetSystem(),
            'created_at' => $run->createdAt()->format(\DATE_ATOM),
            'started_at' => $run->startedAt()?->format(\DATE_ATOM),
            'finished_at' => $run->finishedAt()?->format(\DATE_ATOM),
            'caused_by' => $run->cause(),
            'warnings' => $run->warningCount(),
            'error' => null === $run->errorMessage() && null === $error ? null : [
                'message' => $run->errorMessage() ?? self::string($error['message'] ?? null),
                'class' => self::string($error['class'] ?? null),
                'category' => self::string($error['category'] ?? null),
            ],
        ];
    }

    public static function duration(WorkflowRun $run): string
    {
        $started = $run->startedAt();
        if (null === $started) {
            return '';
        }
        $finished = $run->finishedAt();
        $seconds = ($finished ?? new \DateTimeImmutable())->getTimestamp() - $started->getTimestamp();

        return self::seconds($seconds).(null === $finished ? ' so far' : '');
    }

    public static function seconds(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => $seconds.' s',
            $seconds < 3600 => \sprintf('%d min %02d s', intdiv($seconds, 60), $seconds % 60),
            default => \sprintf('%d h %02d min', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)),
        };
    }

    public static function string(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
