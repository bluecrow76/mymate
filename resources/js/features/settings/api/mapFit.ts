import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { MapFit } from '../../topology/lib/fitMap';

const KEY = ['settings', 'map-fit'] as const;

/** How Fit to view frames a map (Settings > Engine > Maps). */
export function useMapFitSettings() {
    return useQuery({
        queryKey: KEY,
        queryFn: async (): Promise<MapFit> => {
            const { data } = await apiClient.get<{ data: MapFit }>('/settings/map-fit');
            return data.data;
        },
    });
}

export function useUpdateMapFitSettings() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (fit: MapFit): Promise<MapFit> => {
            const { data } = await apiClient.put<{ data: MapFit }>('/settings/map-fit', fit);
            return data.data;
        },
        onSuccess: (fit) => {
            qc.setQueryData(KEY, fit);
            // The map pages read it from map-config; refresh it so this browser sees the change now.
            qc.invalidateQueries({ queryKey: ['map-config'] });
        },
    });
}
