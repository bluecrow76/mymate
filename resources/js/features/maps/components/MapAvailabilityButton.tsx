import { useRef } from 'react';
import { ChartBar } from '@phosphor-icons/react';
import { mapAvailabilityPath, navigateTo, useActiveMapId } from '../../../lib/shellStore';
import { useCurrentUser } from '../../auth/api/auth';
import { useMaps } from '../api/maps';
import { keyHint, useMapKeys } from '../../topology/lib/shortcuts';
import { isUncovered } from '../../topology/lib/keyboard';

/** Whether this operator may open availability reports (they show Outages data, so the same grant). */
export function useCanViewAvailability(): boolean {
    const { data: me } = useCurrentUser();
    return me !== undefined && me !== null && me.can_view_outages !== false;
}

/** Open the availability report for a map. */
export function openMapAvailability(mapId: number, name?: string): void {
    navigateTo(mapAvailabilityPath(mapId, name));
}

/**
 * The map toolbar's way into the open map's availability report, beside the map switcher. A opens
 * it from the keyboard (the map's shortcut rules, see topology/lib/shortcuts), not while the button
 * is covered by a dialog. Hidden for operators who can't see outages.
 */
export function MapAvailabilityButton() {
    const mapId = useActiveMapId();
    const { data: maps } = useMaps();
    const allowed = useCanViewAvailability();
    const name = maps?.find((m) => m.id === mapId)?.name;

    const buttonRef = useRef<HTMLButtonElement>(null);
    useMapKeys((e) => {
        if (e.key.toLowerCase() !== 'a' || e.shiftKey || e.repeat || !allowed || mapId === null || !isUncovered(buttonRef.current)) return false;
        openMapAvailability(mapId, name);
        return true;
    });

    if (!allowed || mapId === null) return null;
    return (
        <button
            ref={buttonRef}
            type="button"
            onClick={() => openMapAvailability(mapId, name)}
            title={`Availability report for this map (${keyHint('availability')})`}
            aria-keyshortcuts="A"
            className="pointer-events-auto flex items-center gap-1.5 rounded-full bg-surface/80 px-3 py-1.5 text-[11px] font-medium text-white/65 ring-1 ring-white/10 backdrop-blur-xl transition-colors hover:text-white/90"
        >
            <ChartBar weight="bold" className="h-3.5 w-3.5 text-emerald-300" />
            <span className="hidden sm:inline">Availability</span>
        </button>
    );
}
