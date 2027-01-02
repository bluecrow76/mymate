<?php

namespace App\Actions\Traceroutes;

use App\Enums\TraceReason;
use App\Jobs\RunTraceroutesJob;
use App\Models\AlertEvent;
use App\Models\TraceRun;
use App\Models\TraceTarget;
use App\Support\TracerouteSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Queue the traces that are due, every minute:
 *
 *  - scheduled ones, each target on its own clock so they're spread over the interval;
 *  - around a connection health alert: when the problem starts (before the alert is sent, which
 *    waits for the policy's hold), once more while the alert is open, and after it recovers. A
 *    policy on trial counts too.
 */
class DispatchTraceroutes
{
    /** The second trace of an open alert comes at least this long after the first. */
    private const OPEN_AFTER_MINUTES = 10;

    public function __construct(private readonly TracerouteSettings $settings, private readonly SyncTraceTargets $sync) {}

    public function __invoke(): int
    {
        $settings = $this->settings->all();
        if (! $settings['enabled']) {
            return 0;
        }
        ($this->sync)();

        $jobs = $this->aroundAlerts();
        $taken = array_column($jobs, 'target_id');

        $due = TraceTarget::query()->where('active', true)->whereNotNull('next_run_at')->where('next_run_at', '<=', now())
            ->orderBy('next_run_at')->limit(200)->get();
        foreach ($due as $t) {
            $t->update(['next_run_at' => $this->next($t->next_run_at, $settings['interval_minutes'])]);
            if (! in_array($t->id, $taken, true)) {
                $jobs[] = ['target_id' => $t->id, 'reason' => TraceReason::Scheduled->value, 'events' => []];
            }
        }

        foreach (array_chunk($jobs, max(1, (int) config('mymate.traceroutes.batch', 10))) as $batch) {
            RunTraceroutesJob::dispatch($batch);
        }

        return count($jobs);
    }

    /** One interval after it was due, which keeps the targets spread out; from now after a gap. */
    private function next(Carbon|\DateTimeInterface $due, int $interval): ?Carbon
    {
        if ($interval === 0) {
            return null; // only around alerts: the first trace is the only one that isn't
        }
        $next = Carbon::instance($due)->addMinutes($interval);

        return $next->isPast() ? now()->addMinutes($interval) : $next;
    }

    /** After a change of interval: every target within the new one, spread out again. */
    public function reschedule(int $interval): void
    {
        $targets = TraceTarget::query()->where('active', true)->orderBy('id')->get(['id', 'last_run_at', 'next_run_at']);
        foreach ($targets as $i => $t) {
            if ($t->last_run_at === null) {
                continue; // its first trace is still to come
            }
            $t->update(['next_run_at' => $interval === 0 ? null : now()->addSeconds(intdiv($interval * 60 * $i, max(1, $targets->count())))]);
        }
    }

    /** @return list<array{target_id: int, reason: string, events: list<int>}> */
    private function aroundAlerts(): array
    {
        $events = AlertEvent::withShadow()
            ->where('dedupe_key', 'like', 'device:%:health')
            ->where(static fn ($q) => $q->whereIn('status', ['pending', 'firing', 'resolving'])
                ->orWhere(static fn ($q) => $q->where('status', 'resolved')->whereNotNull('fired_at')->where('resolved_at', '>', now()->subHour())))
            ->get(['id', 'dedupe_key', 'status', 'fired_at', 'breach_started_at', 'resolved_at']);
        if ($events->isEmpty()) {
            return [];
        }

        $byDevice = $events->groupBy(static fn (AlertEvent $e): int => (int) explode(':', $e->dedupe_key)[1]);
        $targets = TraceTarget::query()->where('active', true)->whereIntegerInRaw('device_id', $byDevice->keys())->pluck('id', 'device_id');
        $runs = TraceRun::query()->join('trace_run_alerts AS a', 'a.run_id', '=', 'trace_runs.id')
            ->whereIntegerInRaw('a.alert_event_id', $events->modelKeys())
            ->toBase()->get(['a.alert_event_id', 'trace_runs.reason', 'trace_runs.started_at'])->groupBy('alert_event_id');

        $jobs = [];
        foreach ($byDevice as $deviceId => $deviceEvents) {
            if (! isset($targets[$deviceId])) {
                continue;
            }
            // Several policies can see the same problem: one trace serves them all.
            foreach ($deviceEvents->groupBy(fn (AlertEvent $e): string => $this->wanted($e, $runs[$e->id] ?? collect())?->value ?? '') as $reason => $group) {
                // Held for a while after queueing, as the run is only there once the trace is done.
                if ($reason !== '' && Cache::add("traceroute:queued:{$targets[$deviceId]}:{$reason}:{$group->max('id')}", true, now()->addMinutes(15))) {
                    $jobs[] = ['target_id' => $targets[$deviceId], 'reason' => $reason, 'events' => $group->modelKeys()];
                }
            }
        }

        return $jobs;
    }

    /** The trace an alert still lacks, if any. */
    private function wanted(AlertEvent $e, Collection $runs): ?TraceReason
    {
        if ($e->status === 'resolved') {
            return $runs->isNotEmpty() && ! $runs->contains('reason', TraceReason::Recovered->value) ? TraceReason::Recovered : null;
        }
        if ($runs->isEmpty()) {
            // Traceroutes switched on in the middle of a problem: this isn't its start any more.
            return $e->breach_started_at !== null && $e->breach_started_at->lt(now()->subMinutes(15)) ? TraceReason::AlertOpen : TraceReason::AlertStart;
        }
        $firing = in_array($e->status, ['firing', 'resolving'], true);

        return $firing && ! $runs->contains('reason', TraceReason::AlertOpen->value)
            && Carbon::parse($runs->max('started_at'))->lte(now()->subMinutes(self::OPEN_AFTER_MINUTES))
            ? TraceReason::AlertOpen : null;
    }
}
