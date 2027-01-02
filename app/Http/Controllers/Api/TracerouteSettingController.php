<?php

namespace App\Http\Controllers\Api;

use App\Actions\Traceroutes\DispatchTraceroutes;
use App\Actions\Traceroutes\SyncTraceTargets;
use App\Http\Controllers\Controller;
use App\Http\Requests\Traceroutes\UpdateTracerouteSettingsRequest;
use App\Models\TraceTarget;
use App\Support\TracerouteSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The Traceroutes card on Settings > Engine. Admin-only (route group). */
class TracerouteSettingController extends Controller
{
    public function __construct(private readonly TracerouteSettings $settings) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->settings->all() + ['figures' => $this->figures()]]);
    }

    public function update(UpdateTracerouteSettingsRequest $request, SyncTraceTargets $sync, DispatchTraceroutes $dispatch): JsonResponse
    {
        $before = $this->settings->all();
        $this->settings->save($request->validated());
        $after = $this->settings->all();

        if ($after['enabled']) {
            $sync(); // so the card can say right away how many devices that is
            if (! $before['enabled'] || $after['interval_minutes'] !== $before['interval_minutes']) {
                $dispatch->reschedule($after['interval_minutes']);
            }
        }

        return $this->show();
    }

    /** @return array<string, mixed> */
    private function figures(): array
    {
        $types = DB::table('trace_targets AS t')->join('devices AS d', 'd.id', '=', 't.device_id')->where('t.active', true)
            ->groupBy('d.device_type')->selectRaw('d.device_type, count(*) AS n')->pluck('n', 'device_type');
        $last = TraceTarget::query()->max('last_run_at');
        $bytes = 0;
        foreach (['trace_routes', 'trace_route_hops', 'trace_targets', 'trace_route_stats', 'trace_runs', 'trace_run_alerts'] as $table) {
            $bytes += (int) DB::scalar('SELECT pg_total_relation_size(?::regclass)', [$table]);
        }

        return [
            'routers' => (int) ($types['router'] ?? 0),
            'internet' => (int) ($types['internet'] ?? 0),
            'routes' => DB::table('trace_routes')->count(),
            'runs' => DB::table('trace_runs')->count(),
            'last_run_at' => $last !== null ? Carbon::parse($last)->toIso8601ZuluString() : null,
            'bytes' => $bytes,
        ];
    }
}
