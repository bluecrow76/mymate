<?php

namespace App\Jobs;

use App\Actions\Traceroutes\RecordTrace;
use App\Enums\TraceReason;
use App\Models\TraceTarget;
use App\Services\Trace\Tracer;
use App\Support\EngineLog;
use App\Support\PollStats;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Trace a batch of targets side by side and store the results. */
class RunTraceroutesJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 240;

    public int $tries = 1;

    /** @param list<array{target_id: int, reason: string, events: list<int>}> $batch */
    public function __construct(public array $batch)
    {
        $this->onQueue('traceroute');
    }

    /** Set while a trace started by hand is on its way, for the page to wait on. */
    public static function runningKey(int $targetId): string
    {
        return "traceroute:running:{$targetId}";
    }

    public static function failedKey(int $targetId): string
    {
        return "traceroute:failed:{$targetId}";
    }

    public function handle(Tracer $tracer, RecordTrace $record): void
    {
        // A device deleted or paused since is skipped; started by hand, a paused one is still traced.
        $targets = TraceTarget::query()->with(['device' => fn ($q) => $q->withoutGlobalScope('visibility')])
            ->findMany(array_column($this->batch, 'target_id'))->keyBy('id');
        $jobs = collect($this->batch)->filter(fn (array $b): bool => isset($targets[$b['target_id']])
            && $targets[$b['target_id']]->device !== null
            && ($targets[$b['target_id']]->active || $b['reason'] === TraceReason::Manual->value))->keyBy('target_id');

        $at = now()->toImmutable();
        try {
            $results = $tracer->trace($jobs->map(fn (array $b): array => [
                'address' => $targets[$b['target_id']]->address,
                'source' => $targets[$b['target_id']]->device->ping_source ?: null,
            ])->all());

            foreach ($jobs as $id => $b) {
                if (($results[$id] ?? null) === null) {
                    Cache::put(self::failedKey($id), true, now()->addMinutes(10));
                    PollStats::recordFailure('traceroute');

                    continue;
                }
                Cache::forget(self::failedKey($id));
                try {
                    $record($targets[$id], $results[$id], TraceReason::from($b['reason']), $b['events'], $at);
                } catch (Throwable $e) {
                    EngineLog::warning('traceroute: result not stored', ['target_id' => $id, 'error' => $e->getMessage()]);
                }
            }
        } finally {
            foreach ($this->batch as $b) {
                Cache::forget(self::runningKey($b['target_id']));
            }
        }
    }

    public function failed(?Throwable $e): void
    {
        foreach ($this->batch as $b) {
            Cache::forget(self::runningKey($b['target_id']));
            Cache::put(self::failedKey($b['target_id']), true, now()->addMinutes(10));
            PollStats::recordFailure('traceroute');
        }
    }
}
