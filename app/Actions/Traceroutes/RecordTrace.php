<?php

namespace App\Actions\Traceroutes;

use App\Enums\DeviceStatus;
use App\Enums\TraceReason;
use App\Models\AlertEvent;
use App\Models\Device;
use App\Models\TraceRoute;
use App\Models\TraceRun;
use App\Models\TraceTarget;
use App\Services\AsLookup\AsLookup;
use App\Services\Trace\TraceHop;
use App\Support\EngineLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Store one finished trace.
 *
 * Every trace that reached the device updates the day's figures for its route. It's also kept in
 * full when there's something to look back at: it was taken around an alert or by hand, it found a
 * problem, or its route is new.
 *
 * Routers don't answer every trace, and with shared load several can take turns at one hop. So a
 * trace is on a known route when each hop is an address that answered this time, or is silent on
 * either side. A hop that was silent when the route was stored is filled in when it answers.
 */
class RecordTrace
{
    public function __construct(private readonly AsLookup $asLookup) {}

    /**
     * @param  list<TraceHop>  $hops
     * @param  list<int>  $eventIds
     */
    public function __invoke(TraceTarget $target, array $hops, TraceReason $reason, array $eventIds = [], ?CarbonImmutable $at = null): ?TraceRun
    {
        $at ??= CarbonImmutable::now();
        while ($hops !== [] && end($hops)->address === null) {
            array_pop($hops);
        }
        if ($hops === []) {
            return null;
        }
        $last = end($hops);
        $reached = SyncTraceTargets::same((string) $last->address, $target->address);

        // Outside the transaction: a remote lookup can take seconds.
        $owners = $this->owners($hops);

        return DB::transaction(function () use ($target, $hops, $reason, $eventIds, $at, $last, $reached, $owners): ?TraceRun {
            $target = TraceTarget::query()->lockForUpdate()->find($target->id);
            if ($target === null) {
                return null;
            }
            $healthy = $reached && $this->healthy($target);
            $first = $target->last_run_at === null;
            $route = $this->route($target, $hops, $reached, $owners, $at);
            $known = $reached ? $this->lastUsed($target, $route) : null;
            $before = $this->baseline($target);

            if ($reached) {
                $this->addToDay($target, $route, $hops, $healthy, $at);
                $this->noteChange($target, $route, $known, $at);
            }
            $target->last_run_at = $at;
            if ($healthy) {
                $target->last_healthy_at = $at;
                $target->last_healthy_route_id = $route->id;
                $target->last_healthy_hops = self::figures($hops);
            }
            $target->save();

            if ($reason === TraceReason::Scheduled && $reached && $known === null) {
                $reason = $first ? TraceReason::First : TraceReason::NewRoute;
            }
            if ($reason === TraceReason::Scheduled && $healthy) {
                return null;
            }
            if ($reason === TraceReason::Scheduled && ! $reached) {
                $this->dropRepeat($target, $route);
            }
            // Compared with what was normal before it: on a healthy change of route, the old route.
            $run = TraceRun::query()->create([
                'target_id' => $target->id, 'route_id' => $route->id, 'reason' => $reason, 'started_at' => $at,
                'healthy' => $healthy, 'reached' => $reached,
                'avg_ms' => $reached ? $last->avgMs : null, 'loss_pct' => $reached ? $last->lossPct : null,
                'hops' => self::figures($hops),
            ] + $before);
            $run->alerts()->withoutGlobalScopes()->attach(AlertEvent::withShadow()->whereKey($eventIds)->pluck('id'));

            return $run;
        });
    }

    /** No connection health problem open on the device (a policy on trial counts), and it isn't down. */
    private function healthy(TraceTarget $target): bool
    {
        return ! AlertEvent::withShadow()->where('dedupe_key', "device:{$target->device_id}:health")
            ->whereIn('status', ['pending', 'firing', 'resolving'])->exists()
            && Device::withoutGlobalScope('visibility')->whereKey($target->device_id)->value('status') !== DeviceStatus::Down;
    }

    /**
     * @param  list<TraceHop>  $hops
     * @param  array<string, array{asn: int, as_name: string}>  $owners
     */
    private function route(TraceTarget $target, array $hops, bool $reached, array $owners, CarbonImmutable $at): TraceRoute
    {
        $known = $reached ? $this->matching($target, $hops) : null;
        $addresses = array_map(static fn (TraceHop $h): ?string => $h->address, $hops);
        if ($known !== null) {
            // Keep the addresses it's known by; only silent hops are filled in.
            $stored = DB::table('trace_route_hops')->where('route_id', $known->id)->orderBy('position')->pluck('address')->all();
            $filled = array_map(static fn (?string $old, ?string $new): ?string => $old ?? $new, $stored, $addresses);
            $addresses = $filled;
            if ($filled === $stored || TraceRoute::query()->where('hash', self::hash($filled))->exists()) {
                $this->describe($known, $hops, $owners);

                return $known;
            }
            $known->update(['hash' => self::hash($filled)]);
            foreach ($filled as $i => $address) {
                DB::table('trace_route_hops')->where('route_id', $known->id)->where('position', $i + 1)->update(['address' => $address]);
            }
            $this->describe($known, $hops, $owners);

            return $known;
        }

        $route = TraceRoute::query()->createOrFirst(['hash' => self::hash($addresses)], ['hop_count' => count($hops), 'first_seen_at' => $at]);
        if ($route->wasRecentlyCreated) {
            DB::table('trace_route_hops')->insert(array_map(static fn (int $i, ?string $a): array => [
                'route_id' => $route->id, 'position' => $i + 1, 'address' => $a,
            ], array_keys($addresses), $addresses));
        }
        $this->describe($route, $hops, $owners);

        return $route;
    }

    /** @param list<TraceHop> $hops */
    private function matching(TraceTarget $target, array $hops): ?TraceRoute
    {
        $candidates = DB::table('trace_route_stats AS s')->join('trace_routes AS r', 'r.id', '=', 's.route_id')
            ->where('s.target_id', $target->id)->where('r.hop_count', count($hops))
            ->groupBy('s.route_id')->orderByRaw('max(s.last_seen_at) DESC')->limit(20)->pluck('s.route_id');
        $routes = DB::table('trace_route_hops')->whereIntegerInRaw('route_id', $candidates)->orderBy('position')->get(['route_id', 'address'])->groupBy('route_id');

        foreach ($candidates as $id) {
            foreach ($routes[$id] as $i => $r) {
                if ($r->address !== null && $hops[$i]->address !== null && ! in_array($r->address, $hops[$i]->addresses, true) && $r->address !== $hops[$i]->address) {
                    continue 2;
                }
            }

            return TraceRoute::query()->find($id);
        }

        return null;
    }

    /**
     * Names and owners of the hops, where they're still missing: as they were when first seen.
     *
     * @param  list<TraceHop>  $hops
     * @param  array<string, array{asn: int, as_name: string}>  $owners
     */
    private function describe(TraceRoute $route, array $hops, array $owners): void
    {
        $rows = DB::table('trace_route_hops')->where('route_id', $route->id)->whereNotNull('address')
            ->where(static fn ($q) => $q->whereNull('name')->orWhereNull('asn'))->get();
        foreach ($rows as $row) {
            $hop = $hops[$row->position - 1] ?? null;
            $set = [];
            if ($row->name === null && $hop?->name !== null && $hop->address === $row->address) {
                $set['name'] = mb_substr($hop->name, 0, 255);
            }
            if ($row->asn === null && isset($owners[$row->address])) {
                $set += $owners[$row->address];
            }
            if ($set !== []) {
                DB::table('trace_route_hops')->where('route_id', $route->id)->where('position', $row->position)->update($set);
            }
        }
    }

    /**
     * @param  list<TraceHop>  $hops
     * @return array<string, array{asn: int, as_name: string}>
     */
    private function owners(array $hops): array
    {
        try {
            $found = $this->asLookup->find(array_merge(...array_map(static fn (TraceHop $h): array => [...$h->addresses, ...($h->address !== null ? [$h->address] : [])], $hops)));
        } catch (Throwable $e) {
            EngineLog::warning('traceroute: AS lookup failed', ['error' => $e->getMessage()]);

            return [];
        }

        return array_map(static fn ($as): array => ['asn' => $as->asn, 'as_name' => mb_substr($as->name, 0, 255)], $found);
    }

    /** When this target last used the route, before this trace. */
    private function lastUsed(TraceTarget $target, TraceRoute $route): ?CarbonImmutable
    {
        $at = DB::table('trace_route_stats')->where('target_id', $target->id)->where('route_id', $route->id)->max('last_seen_at');

        return $at !== null ? CarbonImmutable::parse($at) : null;
    }

    /** A change is a route not used lately: taking turns between the same few isn't one, and going back clears it. */
    private function noteChange(TraceTarget $target, TraceRoute $route, ?CarbonImmutable $lastUsed, CarbonImmutable $at): void
    {
        if ($target->last_route_id !== null && $target->last_route_id !== $route->id) {
            if ($target->changed_from_route_id === $route->id) {
                $target->fill(['changed_at' => null, 'changed_from_at' => null, 'changed_from_route_id' => null, 'changed_from_hops' => null]);
            } elseif ($lastUsed === null || $lastUsed->lt($at->subDays((int) config('mymate.traceroutes.known_days', 7)))) {
                $target->fill([
                    'changed_at' => $at,
                    'changed_from_at' => $this->lastUsed($target, TraceRoute::query()->find($target->last_route_id)) ?? $target->last_run_at,
                    'changed_from_route_id' => $target->last_route_id,
                    'changed_from_hops' => $target->last_healthy_route_id === $target->last_route_id ? $target->last_healthy_hops : null,
                ]);
            }
        }
        $target->last_route_id = $route->id;
    }

    /** @param list<TraceHop> $hops */
    private function addToDay(TraceTarget $target, TraceRoute $route, array $hops, bool $healthy, CarbonImmutable $at): void
    {
        $key = ['target_id' => $target->id, 'route_id' => $route->id, 'day' => $at->toDateString(), 'healthy' => $healthy];
        $row = DB::table('trace_route_stats')->where($key)->first();
        $last = end($hops);
        $ms = (float) ($last->avgMs ?? 0);
        $n = (int) ($row->traces ?? 0);
        $mean = static fn (float $old, float $new): float => round(($old * $n + $new) / ($n + 1), 3);

        $old = $row !== null ? json_decode($row->hops, true) : [];
        $merged = [];
        foreach ($hops as $i => $h) {
            $o = $old[$i] ?? ['n' => 0, 'min' => null, 'avg' => null, 'max' => null, 'loss' => 0];
            if ($h->avgMs !== null) {
                $o['avg'] = round((($o['avg'] ?? 0) * $o['n'] + $h->avgMs) / ($o['n'] + 1), 2);
                $o['min'] = $o['min'] === null ? $h->avgMs : min($o['min'], $h->avgMs);
                $o['max'] = $o['max'] === null ? $h->avgMs : max($o['max'], $h->avgMs);
                $o['n']++;
            }
            $o['loss'] = round(($o['loss'] * $n + $h->lossPct) / ($n + 1), 1);
            $merged[] = $o;
        }

        DB::table('trace_route_stats')->updateOrInsert($key, [
            'traces' => $n + 1,
            'first_seen_at' => $row->first_seen_at ?? $at,
            'last_seen_at' => $at,
            'min_ms' => min($row->min_ms ?? $ms, $ms),
            'avg_ms' => $mean((float) ($row->avg_ms ?? 0), $ms),
            'max_ms' => max($row->max_ms ?? $ms, $ms),
            'loss_pct' => $mean((float) ($row->loss_pct ?? 0), $last->lossPct),
            'hops' => json_encode($merged),
        ]);
    }

    /** @return array{baseline_route_id: ?int, baseline_at: ?CarbonImmutable, baseline_hops: ?list<array{avg: ?float, loss: float}>} */
    private function baseline(TraceTarget $target): array
    {
        return ['baseline_route_id' => $target->last_healthy_route_id, 'baseline_at' => $target->last_healthy_at, 'baseline_hops' => $target->last_healthy_hops];
    }

    /** A device that never answers a trace keeps one such run, the latest, rather than one per interval. */
    private function dropRepeat(TraceTarget $target, TraceRoute $route): void
    {
        $previous = TraceRun::query()->where('target_id', $target->id)->latest('started_at')->latest('id')->first();
        if ($previous?->reason === TraceReason::Scheduled && ! $previous->reached && $previous->route_id === $route->id) {
            $previous->delete();
        }
    }

    /**
     * @param  list<TraceHop>  $hops
     * @return list<array{avg: ?float, loss: float}>
     */
    private static function figures(array $hops): array
    {
        return array_map(static fn (TraceHop $h): array => ['avg' => $h->avgMs, 'loss' => $h->lossPct], $hops);
    }

    /** @param list<?string> $addresses */
    private static function hash(array $addresses): string
    {
        return sha1(implode('>', array_map(static fn (?string $a): string => $a ?? '*', $addresses)));
    }
}
