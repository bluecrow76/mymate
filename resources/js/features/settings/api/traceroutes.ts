import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

export interface TracerouteInput {
    enabled: boolean;
    interval_minutes: number; // 0 = only around alerts
    healthy_days: number; // 0 = forever
    alert_days: number; // 0 = forever
}

export interface TracerouteView extends TracerouteInput {
    figures: { routers: number; internet: number; routes: number; runs: number; last_run_at: string | null; bytes: number };
}

const key = ['traceroute-settings'] as const;

export function useTracerouteSettings() {
    return useQuery({
        queryKey: key,
        queryFn: async () => (await apiClient.get<{ data: TracerouteView }>('/settings/traceroutes')).data.data,
        refetchInterval: 60_000,
    });
}

export function useSaveTracerouteSettings() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (input: TracerouteInput) => (await apiClient.put<{ data: TracerouteView }>('/settings/traceroutes', input)).data.data,
        onSuccess: (data) => qc.setQueryData(key, data),
    });
}
