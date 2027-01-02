<?php

namespace App\Actions\Traceroutes;

use App\Enums\DeviceStatus;
use App\Jobs\RunTraceroutesJob;
use App\Models\Device;
use App\Models\TraceRun;
use App\Models\TraceSource;
use App\Models\TraceTarget;
use App\Support\AsLookupSettings;
use App\Support\TracerouteSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What the device page's Traceroutes tab shows: how things stand, the latest trace beside the last
 * healthy one, every route seen lately, and the traces kept in full.
 */
class DeviceTraceroutes
{
    private const RUNS = 50;

    /** A healthy change of route is news for this long. After that it's just the route. */
    private const NEWS_HOURS = 24;

    public function __construct(
        private readonly TracerouteSettings $settings,
        private readonly AsLookupSettings $asSettings,
        private readonly CompareRoutes $compare,
    ) {}

    /** The target of the device's address as it is now. */
    public static function target(Device $device): ?TraceTarget
    {
        $source = TraceSource::query()->where('kind', TraceSource::SERVER)->value('id');

        return $source === null || $device->mgmt_ip === null ? null : TraceTarget::query()
            ->where('source_id', $source)->where('device_id', $device->id)->get()
            ->first(static fn (TraceTarget $t): bool => SyncTraceTargets::same($t->address, $device->mgmt_ip));
    }

    /** Whether the device has anything to show on the tab. */
    public static function hasHistory(Device $device): bool
    {
        return TraceTarget::query()->where('device_id', $device->id)->whereNotNull('last_run_at')->exists();
    }

    /** @return array<string, mixed> */
    public function __invoke(Device $device): array
    {
        $target = self::target($device);
        $settings = $this->settings->all();
        // Older addresses of the device count as its history too.
        $targetIds = TraceTarget::query()->where('device_id', $device->id)->pluck('id')->all();

        $latest = $target !== null ? $this->latest($target) : null;
        $routes = $this->routes($targetIds, $settings['healthy_days']);
        $comparison = $latest !== null ? $this->comparison($latest, $this->baseline($target, $latest)) : null;

        return [
            'enabled' => $settings['enabled'],
            'automatic' => $device->monitored && $device->agent_id === null && SyncTraceTargets::traced($device),
            'by_agent' => $device->agent_id !== null,
            'paused' => ! $device->monitored,
            'address' => $device->mgmt_ip,
            'interval_minutes' => $settings['interval_minutes'],
            'healthy_days' => $settings['healthy_days'],
            'as_lookups' => $this->asSettings->all()['enabled'],
            'next_run_at' => $settings['enabled'] && $target?->active ? self::iso($target->next_run_at) : null,
            'running' => $target !== null && Cache::has(RunTraceroutesJob::runningKey($target->id)),
            'failed' => $target !== null && Cache::has(RunTraceroutesJob::failedKey($target->id)),
            'summary' => $latest !== null ? $this->summary($device, $target, $latest, $comparison, $routes) : null,
            'comparison' => $comparison,
            'routes' => array_map(static fn (array $r): array => $r + ['in_use' => $r['id'] === $target?->last_route_id], $routes),
            'runs' => $this->runs($targetIds),
        ];
    }

    /** One kept trace, beside the healthy trace that came before it. */
    public function run(TraceRun $run): array
    {
        return $this->comparison(self::side($run), $run->baseline_hops === null ? null : [
            'at' => $run->baseline_at, 'route_id' => $run->baseline_route_id, 'hops' => $run->baseline_hops, 'healthy' => true, 'reached' => true,
        ]);
    }

    /** @return array{at: ?CarbonInterface, route_id: ?int, hops: list<array{avg: ?float, loss: float}>, healthy: bool, reached: bool} */
    private static function side(TraceRun $run): array
    {
        return ['at' => $run->started_at, 'route_id' => $run->route_id, 'hops' => $run->hops, 'healthy' => $run->healthy, 'reached' => $run->reached];
    }

    private function latest(TraceTarget $target): ?array
    {
        $run = TraceRun::query()->where('target_id', $target->id)->latest('started_at')->latest('id')->first();
        if ($target->last_healthy_at !== null && ($run === null || $run->started_at->lt($target->last_healthy_at))) {
            return ['at' => $target->last_healthy_at, 'route_id' => $target->last_healthy_route_id, 'hops' => $target->last_healthy_hops, 'healthy' => true, 'reached' => true];
        }

        return $run !== null ? self::side($run) : null;
    }

    /** During a problem: the last healthy trace. Healthy again on another route: the last one on the old route. */
    private function baseline(TraceTarget $target, array $latest): ?array
    {
        if ($target->changed_from_hops !== null && $target->changed_from_route_id !== $latest['route_id'] && $target->last_healthy_route_id === $latest['route_id']) {
            return ['at' => $target->changed_from_at, 'route_id' => $target->changed_from_route_id, 'hops' => $target->changed_from_hops, 'healthy' => true, 'reached' => true];
        }
        if ($latest['healthy'] || $target->last_healthy_at === null) {
            return null;
        }

        return ['at' => $target->last_healthy_at, 'route_id' => $target->last_healthy_route_id, 'hops' => $target->last_healthy_hops, 'healthy' => true, 'reached' => true];
    }

    /** @return array<string, mixed> */
    private function comparison(array $now, ?array $before): array
    {
        $hops = $this->hops(array_filter([$now['route_id'], $before['route_id'] ?? null]));
        $now = self::present($now, $hops);
        $before = $before !== null ? self::present($before, $hops) : null;
        $rows = $before !== null ? ($this->compare)($before['hops'], $now['hops'])
            : array_map(static fn (int $i): array => ['before' => null, 'after' => $i, 'state' => 'same'], array_keys($now['hops']));
        $slower = $before !== null && $now['reached'] ? CompareRoutes::slowerFrom($rows, $before['hops'], $now['hops']) : null;

        return ['now' => $now, 'before' => $before, 'rows' => $rows, 'slower_from_row' => $slower];
    }

    /**
     * @param  array<int, list<array<string, mixed>>>  $routes
     * @return array<string, mixed>
     */
    private static function present(array $side, array $routes): array
    {
        $hops = [];
        foreach ($side['hops'] as $i => $h) {
            $known = $routes[$side['route_id']][$i] ?? ['ip' => null, 'name' => null, 'asn' => null, 'as_name' => null, 'device' => null];
            // A silent hop the route knows by address still says who it is, without a time.
            $hops[] = $known + ['avg_ms' => $h['avg'], 'loss_pct' => $h['loss']];
        }

        return [
            'at' => self::iso($side['at']), 'route_id' => $side['route_id'], 'healthy' => $side['healthy'], 'reached' => $side['reached'],
            'avg_ms' => $side['reached'] && $hops !== [] ? end($hops)['avg_ms'] : null, 'hops' => $hops,
        ];
    }

    /**
     * The hops of some routes. One that's a device in My Mate is named after it, as far as the
     * operator may see that device.
     *
     * @param  array<int, int>  $routeIds
     * @return array<int, list<array{ip: ?string, name: ?string, asn: ?int, as_name: ?string, device: ?array{id: int, name: string}}>>
     */
    private function hops(array $routeIds): array
    {
        $rows = DB::table('trace_route_hops')->whereIntegerInRaw('route_id', array_unique($routeIds))->orderBy('route_id')->orderBy('position')->get();
        $devices = Device::query()->inPollScope(null)->whereIn('mgmt_ip', $rows->pluck('address')->filter()->unique()->values())
            ->get(['id', 'name', 'mgmt_ip'])->keyBy('mgmt_ip');

        return $rows->groupBy('route_id')->map(static fn (Collection $hops): array => $hops->map(static fn (object $h): array => [
            'ip' => $h->address, 'name' => $h->name, 'asn' => $h->asn !== null ? (int) $h->asn : null, 'as_name' => $h->as_name,
            'device' => isset($devices[$h->address]) ? ['id' => $devices[$h->address]->id, 'name' => $devices[$h->address]->name] : null,
        ])->values()->all())->all();
    }

    /**
     * @param  list<int>  $targetIds
     * @return list<array<string, mixed>>
     */
    private function routes(array $targetIds, int $days): array
    {
        // Problem traces only set a route's figures while it has no healthy ones.
        $rows = DB::table('trace_route_stats')->whereIntegerInRaw('target_id', $targetIds)
            ->when($days > 0, static fn ($q) => $q->where('day', '>=', now()->subDays($days)->toDateString()))
            ->groupBy('route_id', 'healthy')
            ->selectRaw('route_id, healthy, sum(traces) AS traces, min(first_seen_at) AS first_seen_at, max(last_seen_at) AS last_seen_at,
                min(min_ms) AS min_ms, max(max_ms) AS max_ms, sum(avg_ms * traces) / sum(traces) AS avg_ms, sum(loss_pct * traces) / sum(traces) AS loss_pct')
            ->get()->groupBy('route_id');
        $hops = $this->hops($rows->keys()->all());

        return $rows->map(static function (Collection $r, int $id) use ($hops): array {
            $f = $r->firstWhere('healthy', true) ?? $r->first();

            return [
                'id' => $id,
                'hops' => $hops[$id] ?? [],
                'first_seen_at' => self::iso($r->min('first_seen_at')),
                'last_seen_at' => self::iso($r->max('last_seen_at')),
                'traces' => (int) $r->sum('traces'),
                'min_ms' => round((float) $f->min_ms, 1), 'avg_ms' => round((float) $f->avg_ms, 1), 'max_ms' => round((float) $f->max_ms, 1),
                'loss_pct' => round((float) $f->loss_pct, 1),
                'healthy' => (bool) $f->healthy,
            ];
        })->sortByDesc('last_seen_at')->values()->all();
    }

    /**
     * @param  list<int>  $targetIds
     * @return list<array<string, mixed>>
     */
    private function runs(array $targetIds): array
    {
        $runs = TraceRun::query()->whereIntegerInRaw('target_id', $targetIds)->with('alerts:id,message,status')
            ->latest('started_at')->latest('id')->limit(self::RUNS)->get();
        $hops = $this->hops($runs->pluck('route_id')->filter()->all());

        return $runs->map(static fn (TraceRun $r): array => [
            'id' => $r->id, 'at' => self::iso($r->started_at), 'reason' => $r->reason->value, 'healthy' => $r->healthy, 'reached' => $r->reached,
            'avg_ms' => $r->avg_ms, 'loss_pct' => $r->loss_pct, 'route_id' => $r->route_id, 'hops' => $hops[$r->route_id] ?? [],
            'alert_ids' => $r->alerts->modelKeys(),
        ])->all();
    }

    /**
     * How things stand: `unreached`, `changed`, `slower`, `alternating` or `stable`, with what the
     * page needs to say it.
     *
     * @param  list<array<string, mixed>>  $routes
     * @return array<string, mixed>
     */
    private function summary(Device $device, TraceTarget $target, array $latest, array $comparison, array $routes): array
    {
        $now = $comparison['now']['hops'];
        $changedRow = collect($comparison['rows'])->search(static fn (array $r): bool => $r['state'] !== 'same');
        $slower = $comparison['slower_from_row'];
        $changed = $target->changed_at !== null && $target->last_route_id !== $target->changed_from_route_id && $changedRow !== false
            && (! $latest['healthy'] || $target->changed_at->gt(now()->subHours(self::NEWS_HOURS)));
        $recent = array_filter($routes, static fn (array $r): bool => $r['last_seen_at'] >= self::iso(now()->subDays((int) config('mymate.traceroutes.known_days', 7))));
        $current = collect($routes)->firstWhere('id', $target->last_route_id);
        $before = $comparison['before']['avg_ms'] ?? null;
        $after = $comparison['now']['avg_ms'];

        return [
            'state' => match (true) {
                ! $latest['reached'] => 'unreached',
                $changed => 'changed',
                ! $latest['healthy'] && $slower !== null => 'slower',
                $target->changed_at === null && count($recent) > 1 => 'alternating',
                default => 'stable',
            },
            'problem' => ! $latest['healthy'],
            'down' => $device->status === DeviceStatus::Down,
            'at' => self::iso($latest['at']),
            'delta_ms' => $before !== null && $after !== null ? round($after - $before, 1) : null,
            'last_answer' => ! $latest['reached'] && $now !== [] ? count($now) : null,
            'changed_row' => $changedRow === false ? null : $changedRow,
            'changed_at' => self::iso($target->changed_at),
            'changed_from_at' => self::iso($target->changed_from_at),
            'others_changed' => $changed ? $this->othersChanged($target) : 0,
            'routes_recent' => count($recent),
            'since' => $current['first_seen_at'] ?? null,
            'traces' => $current['traces'] ?? 0,
            'min_ms' => $current['min_ms'] ?? null, 'avg_ms' => $current['avg_ms'] ?? null, 'max_ms' => $current['max_ms'] ?? null,
        ];
    }

    /**
     * Other devices whose route changed around the same time. A change is only known to lie between
     * two traces, so that's the overlap of those times.
     */
    private function othersChanged(TraceTarget $target): int
    {
        return TraceTarget::query()->whereKeyNot($target->id)->where('active', true)->whereNotNull('changed_at')
            ->where('changed_at', '>=', $target->changed_from_at)->where('changed_from_at', '<=', $target->changed_at)
            ->whereHas('device')->count();
    }

    private static function iso(CarbonInterface|string|null $at): ?string
    {
        return $at === null ? null : Carbon::parse($at)->toIso8601ZuluString();
    }
}
