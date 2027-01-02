import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

export interface AsLookupInput {
    enabled: boolean;
    type: 'local' | 'remote';
    auto_update: boolean;
    interval: 'week' | 'month';
    warn_months: number; // 0 = never
    source_url: string;
}

export interface AsLookupView extends AsLookupInput {
    default_source_url: string;
    updating: boolean;
    next_update_at: string | null;
    error: { message: string; rejected: boolean; at: string | null } | null;
    list: {
        ranges_v4: number;
        ranges_v6: number;
        names: number;
        published_at: string;
        loaded_at: string;
        checked_at: string;
        source: string; // the download address, or "upload"
        old: boolean;
        bytes: number;
    } | null;
    remote: { service: string; answers: number; answer_days: number; answered_at: string | null; failed_at: string | null; bytes: number };
}

const key = ['as-lookup'] as const;

export function useAsLookup() {
    return useQuery({
        queryKey: key,
        queryFn: async () => (await apiClient.get<{ data: AsLookupView }>('/settings/as-lookup')).data.data,
        // An update runs in the background: follow it until it's done.
        refetchInterval: (q) => (q.state.data?.updating ? 2000 : false),
    });
}

function useAsLookupMutation<T>(send: (input: T) => Promise<{ data: { data: AsLookupView } }>) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (input: T) => (await send(input)).data.data,
        onSuccess: (data) => qc.setQueryData(key, data),
    });
}

export const useSaveAsLookup = () => useAsLookupMutation((input: AsLookupInput) => apiClient.put('/settings/as-lookup', input));

/** Update the list now: download it, or load the given file. */
export const useUpdateAsList = () =>
    useAsLookupMutation((file: File | null) => {
        const body = new FormData();
        if (file) body.append('file', file);
        return apiClient.post('/settings/as-lookup/list', body);
    });

export const useRemoveAsList = () => useAsLookupMutation((_: void) => apiClient.delete('/settings/as-lookup/list'));

/** Ask the remote service for a sign of life. */
export const useTestAsLookup = () => useAsLookupMutation((_: void) => apiClient.post('/settings/as-lookup/test'));
