<?php

namespace App\Actions\Traceroutes;

use App\Support\TracerouteSettings;
use Illuminate\Support\Facades\DB;

/**
 * Drop stored traceroutes past their keep times: daily figures, and the traces kept in full that
 * belong to no alert, after the healthy one; traces of an alert after the alert one, and never
 * while the alert is open. Routes nothing refers to go last.
 */
class PruneTraceroutes
{
    public function __construct(private readonly TracerouteSettings $settings) {}

    public function __invoke(): void
    {
        ['healthy_days' => $healthy, 'alert_days' => $alert] = $this->settings->all();

        if ($healthy > 0) {
            DB::table('trace_route_stats')->where('day', '<', now()->subDays($healthy)->toDateString())->delete();
            DB::table('trace_runs')->where('started_at', '<', now()->subDays($healthy))
                ->whereNotExists(static fn ($q) => $q->from('trace_run_alerts')->whereColumn('run_id', 'trace_runs.id'))->delete();
        }
        if ($alert > 0) {
            DB::table('trace_runs')->where('started_at', '<', now()->subDays($alert))
                ->whereExists(static fn ($q) => $q->from('trace_run_alerts')->whereColumn('run_id', 'trace_runs.id'))
                ->whereNotExists(static fn ($q) => $q->from('trace_run_alerts AS a')->join('alert_events AS e', 'e.id', '=', 'a.alert_event_id')
                    ->whereColumn('a.run_id', 'trace_runs.id')->where('e.status', '!=', 'resolved'))->delete();
        }

        $unused = DB::table('trace_routes AS r')
            ->whereNotExists(static fn ($q) => $q->from('trace_route_stats')->whereColumn('route_id', 'r.id'))
            ->whereNotExists(static fn ($q) => $q->from('trace_runs')->where(static fn ($q) => $q->whereColumn('route_id', 'r.id')->orWhereColumn('baseline_route_id', 'r.id')))
            ->whereNotExists(static fn ($q) => $q->from('trace_targets')->where(static fn ($q) => $q->whereColumn('last_route_id', 'r.id')
                ->orWhereColumn('last_healthy_route_id', 'r.id')->orWhereColumn('changed_from_route_id', 'r.id')));
        DB::table('trace_routes')->whereIn('id', $unused->select('r.id'))->delete();
    }
}
