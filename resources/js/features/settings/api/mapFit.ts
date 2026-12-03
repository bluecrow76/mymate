import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { MapFit } from '../../topology/lib/fitMap';

/** The three Fit to view sets; `wall` and `geo` are null while "Same as Map page". */
export interface MapFitSets {
    map: MapFit;
    wall: MapFit | null;
    geo: MapFit | null;
}

export interface MapFitSettings {
    data: MapFitSets;
    /** What Reset to defaults loads into the card. */
    defaults: MapFitSets;
}

const KEY = ['settings', 'map-fit'] as const;

/** How Fit to view frames a map (Settings > Engine > Maps). */
export function useMapFitSettings() {
    return useQuery({
        queryKey: KEY,
        queryFn: async (): Promise<MapFitSettings> => (await apiClient.get<MapFitSettings>('/settings/map-fit')).data,
    });
}

export function useUpdateMapFitSettings() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (sets: MapFitSets): Promise<MapFitSettings> => (await apiClient.put<MapFitSettings>('/settings/map-fit', sets)).data,
        onSuccess: (saved) => {
            qc.setQueryData(KEY, saved);
            // The map pages read it from map-config; refresh it so this browser sees the change now.
            qc.invalidateQueries({ queryKey: ['map-config'] });
        },
    });
}
