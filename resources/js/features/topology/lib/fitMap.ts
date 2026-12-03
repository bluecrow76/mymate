import { useCallback } from 'react';
import { getViewportForBounds, useReactFlow, useStoreApi, type Rect, type Viewport } from '@xyflow/react';
import { useContrast } from '../../../lib/theme';

/**
 * How Fit to view frames a map (Settings > Engine > Maps), from /api/map-config or a wallboard's
 * share. Padding is the % of space left around the contents; `align: 'top'` puts the contents just
 * under the toolbar instead of centring them, with `top_gap` above them in the given unit.
 */
export interface MapFit {
    padding: number;
    padding_high_contrast: number;
    align: 'centre' | 'top';
    top_gap_unit: 'sides' | 'pct' | 'px';
    top_gap: number;
    max_zoom: number;
}

/** What the app did before these were settings; used until the server's values arrive. */
export const DEFAULT_MAP_FIT: MapFit = {
    padding: 30,
    padding_high_contrast: 8,
    align: 'centre',
    top_gap_unit: 'sides',
    top_gap: 0,
    max_zoom: 200,
};

/** The fitted padding as React Flow takes it: a fraction (0.3 = the contents fill about 1/1.3). */
export function fitPadding(fit: MapFit | undefined, highContrast: boolean): number {
    const f = fit ?? DEFAULT_MAP_FIT;
    return (highContrast ? f.padding_high_contrast : f.padding) / 100;
}

/**
 * The viewport that frames `bounds` on a `width` x `height` canvas. Centred is React Flow's own
 * fit; top keeps the same zoom and the left-right centring and only moves the contents up, so all
 * the spare space ends up below. It never puts them lower than centring would.
 */
export function fitViewport(
    bounds: Rect, width: number, height: number, fit: MapFit | undefined, highContrast: boolean,
    minZoom: number, maxZoom?: number,
): Viewport {
    const f = fit ?? DEFAULT_MAP_FIT;
    const max = Math.max(minZoom, maxZoom ?? f.max_zoom / 100);
    const vp = getViewportForBounds(bounds, width, height, minZoom, max, fitPadding(f, highContrast));
    if (f.align !== 'top') return vp;

    const centredTop = bounds.y * vp.zoom + vp.y; // the gap above the contents when centred
    const side = bounds.x * vp.zoom + vp.x; // the gap at the left (and right)
    const wanted = f.top_gap_unit === 'sides' ? side : f.top_gap_unit === 'pct' ? (height * f.top_gap) / 100 : f.top_gap;
    const gap = Math.max(0, Math.min(wanted, centredTop));
    return { ...vp, y: gap - bounds.y * vp.zoom };
}

/**
 * Fit to view with the app's settings. Use inside a ReactFlowProvider. `maxZoom` overrides the
 * setting where a canvas has its own reason for a different ceiling (geographic mode).
 */
export function useFitMap(fit: MapFit | undefined, opts: { maxZoom?: number } = {}) {
    const rf = useReactFlow();
    const store = useStoreApi();
    const highContrast = useContrast() === 'high';
    const { maxZoom } = opts;

    return useCallback(
        (o: { duration?: number } = {}) => {
            const { width, height, minZoom } = store.getState();
            const nodes = rf.getNodes().filter((n) => !n.hidden);
            if (nodes.length === 0 || !width || !height) return;
            const vp = fitViewport(rf.getNodesBounds(nodes), width, height, fit, highContrast, minZoom, maxZoom);
            void rf.setViewport(vp, { duration: o.duration });
        },
        [rf, store, fit, highContrast, maxZoom],
    );
}
