import { useRef } from 'react';
import { Wind } from '@phosphor-icons/react';
import { navigateTo, useActiveMapId } from '../../../lib/shellStore';
import type { NetworkMap } from '../../../types';
import { useMaps } from '../../maps/api/maps';
import { isUncovered } from '../../topology/lib/keyboard';
import { keyHint, useMapKeys } from '../../topology/lib/shortcuts';
import { placeKey } from '../lib/place';

/** Open Smokeshow on a map's devices, in topology order. */
export function openMapSmokeshow(map: NetworkMap): void {
    navigateTo(`/smokeshow?view=${placeKey({ kind: 'map', id: map.id })}`);
}

/**
 * The map toolbar's way to smoke graphs of the open map's devices. L (for latency) opens them from
 * the keyboard (the map's shortcut rules, see topology/lib/shortcuts), not while the button is
 * covered by a dialog.
 */
export function MapSmokeshowButton() {
    const mapId = useActiveMapId();
    const { data: maps } = useMaps();
    const map = maps?.find((m) => m.id === mapId);
    const buttonRef = useRef<HTMLButtonElement>(null);
    useMapKeys((e) => {
        if (e.key.toLowerCase() !== 'l' || e.shiftKey || e.repeat || !map || !isUncovered(buttonRef.current)) return false;
        openMapSmokeshow(map);
        return true;
    });

    if (!map) return null;
    return (
        <button
            ref={buttonRef}
            type="button"
            onClick={() => openMapSmokeshow(map)}
            title={`Smoke graphs of latency and packet loss for this map's devices (${keyHint('smokeshow')})`}
            aria-keyshortcuts="L"
            aria-label="Smokeshow"
            className="pointer-events-auto flex items-center gap-1.5 rounded-full bg-surface/80 px-3 py-1.5 text-[11px] font-medium text-white/65 ring-1 ring-white/10 backdrop-blur-xl transition-colors hover:text-white/90"
        >
            <Wind weight="bold" className="h-3.5 w-3.5 text-emerald-300" />
            <span className="hidden sm:inline">Smokeshow</span>
        </button>
    );
}
