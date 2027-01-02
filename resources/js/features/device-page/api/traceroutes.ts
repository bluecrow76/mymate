import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import { devicePageKeys } from './devicePage';

// The Traceroutes tab - mirrors App\Actions\Traceroutes\DeviceTraceroutes.

export interface RouteHop {
    ip: string | null; // null: didn't answer
    name: string | null;
    asn: number | null;
    as_name: string | null;
    device: { id: number; name: string } | null;
}

export interface TraceSide {
    at: string;
    route_id: number | null;
    healthy: boolean;
    reached: boolean;
    avg_ms: number | null;
    hops: (RouteHop & { avg_ms: number | null; loss_pct: number })[];
}

export interface TraceComparison {
    now: TraceSide;
    before: TraceSide | null;
    rows: { before: number | null; after: number | null; state: 'same' | 'changed' | 'new' | 'gone' }[];
    slower_from_row: number | null;
}

export interface SeenRoute {
    id: number;
    hops: RouteHop[];
    first_seen_at: string;
    last_seen_at: string;
    traces: number;
    min_ms: number;
    avg_ms: number;
    max_ms: number;
    loss_pct: number;
    healthy: boolean; // false: only seen during a problem
    in_use: boolean;
}

export type TraceReason = 'scheduled' | 'first' | 'new_route' | 'alert_start' | 'alert_open' | 'recovered' | 'manual';

export interface TraceRun {
    id: number;
    at: string;
    reason: TraceReason;
    healthy: boolean;
    reached: boolean;
    avg_ms: number | null;
    loss_pct: number | null;
    route_id: number | null;
    hops: RouteHop[];
    alert_ids: number[];
}

export interface DeviceTraceroutes {
    enabled: boolean;
    automatic: boolean;
    by_agent: boolean;
    paused: boolean;
    address: string | null;
    interval_minutes: number;
    healthy_days: number;
    as_lookups: boolean;
    next_run_at: string | null;
    running: boolean;
    failed: boolean;
    summary: {
        state: 'unreached' | 'changed' | 'slower' | 'alternating' | 'stable';
        problem: boolean;
        down: boolean;
        at: string;
        delta_ms: number | null;
        last_answer: number | null;
        changed_row: number | null;
        changed_at: string | null;
        changed_from_at: string | null;
        others_changed: number;
        routes_recent: number;
        since: string | null;
        traces: number;
        min_ms: number | null;
        avg_ms: number | null;
        max_ms: number | null;
    } | null;
    comparison: TraceComparison | null;
    routes: SeenRoute[];
    runs: TraceRun[];
}

const key = (id: number) => ['device-page', id, 'traceroutes'] as const;

export function useDeviceTraceroutes(id: number) {
    return useQuery({
        queryKey: key(id),
        queryFn: async () => (await apiClient.get<{ data: DeviceTraceroutes }>(`/devices/${id}/traceroutes`)).data.data,
        refetchInterval: (q) => (q.state.data?.running ? 2000 : 60_000),
    });
}

export function useTraceRun(id: number, runId: number | null) {
    return useQuery({
        queryKey: [...key(id), runId],
        queryFn: async () => (await apiClient.get<{ data: TraceComparison }>(`/devices/${id}/traceroutes/${runId}`)).data.data,
        enabled: runId !== null,
        staleTime: Infinity,
        retry: false,
    });
}

export function useTraceNow(id: number) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async () => (await apiClient.post<{ data: DeviceTraceroutes }>(`/devices/${id}/traceroutes`)).data.data,
        onSuccess: (data) => {
            qc.setQueryData(key(id), data);
            void qc.invalidateQueries({ queryKey: devicePageKeys.summary(id) });
        },
    });
}
