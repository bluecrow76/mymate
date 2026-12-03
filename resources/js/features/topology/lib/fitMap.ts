import { useCallback } from 'react';
import { getViewportForBounds, useReactFlow, useStoreApi, type Rect, type Viewport } from '@xyflow/react';
import { useContrast } from '../../../lib/theme';

export type GapUnit = 'padding' | 'pct' | 'px';

/**
 * How Fit to view frames a map (Settings > Engine > Maps), as the server sends it for one surface
 * (/api/map-config, or a wallboard's share). Padding is the % of space left around the contents.
 * The alignments slide the contents to one side at the same zoom, leaving the gap on that side;
 * `padding` as a gap unit means the gap Fit to view leaves on the tight side.
 */
export interface MapFit {
    padding: number;
    padding_high_contrast: number;
    vertical_align: 'top' | 'centre' | 'bottom';
    vertical_gap_unit: GapUnit;
    vertical_gap: number;
    horizontal_align: 'left' | 'centre' | 'right';
    horizontal_gap_unit: GapUnit;
    horizontal_gap: number;
    /** % - not sent for geographic mode, which keeps its own limit. */
    max_zoom?: number;
}

/** What the app did before these were settings; used until the server's values arrive. */
export const DEFAULT_MAP_FIT: MapFit = {
    padding: 30,
    padding_high_contrast: 8,
    vertical_align: 'centre',
    vertical_gap_unit: 'padding',
    vertical_gap: 0,
    horizontal_align: 'centre',
    horizontal_gap_unit: 'padding',
    horizontal_gap: 0,
    max_zoom: 200,
};

/** The fitted padding as React Flow takes it: a fraction (0.3 = the contents fill about 1/1.3). */
export function fitPadding(fit: MapFit | undefined, highContrast: boolean): number {
    const f = fit ?? DEFAULT_MAP_FIT;
    return (highContrast ? f.padding_high_contrast : f.padding) / 100;
}

/** The closest Fit to view zooms in, as React Flow's zoom factor. */
export function fitMaxZoom(fit: MapFit | undefined): number {
    return (fit?.max_zoom ?? DEFAULT_MAP_FIT.max_zoom!) / 100;
}

/**
 * The viewport that frames `bounds` on a `width` x `height` canvas. Centred both ways is React
 * Flow's own fit. An alignment keeps that zoom and slides the contents towards its side, leaving
 * the configured gap there; it never moves them past where centring would put them.
 */
export function fitViewport(
    bounds: Rect, width: number, height: number, fit: MapFit | undefined, highContrast: boolean,
    minZoom: number, maxZoom?: number,
): Viewport {
    const f = fit ?? DEFAULT_MAP_FIT;
    const max = Math.max(minZoom, maxZoom ?? fitMaxZoom(f));
    const vp = getViewportForBounds(bounds, width, height, minZoom, max, fitPadding(f, highContrast));
    const w = bounds.width * vp.zoom;
    const h = bounds.height * vp.zoom;
    const left = bounds.x * vp.zoom + vp.x; // the gap at the left (and right) when centred
    const top = bounds.y * vp.zoom + vp.y; // the gap above (and below) when centred
    const tight = Math.min(left, top); // what the padding left on the tight side
    const gap = (unit: GapUnit, amount: number, canvas: number, centred: number) => {
        const wanted = unit === 'padding' ? tight : unit === 'pct' ? (canvas * amount) / 100 : amount;
        return Math.max(0, Math.min(wanted, centred));
    };

    let x = vp.x;
    let y = vp.y;
    if (f.horizontal_align !== 'centre') {
        const g = gap(f.horizontal_gap_unit, f.horizontal_gap, width, left);
        x = (f.horizontal_align === 'left' ? g : width - w - g) - bounds.x * vp.zoom;
    }
    if (f.vertical_align !== 'centre') {
        const g = gap(f.vertical_gap_unit, f.vertical_gap, height, top);
        y = (f.vertical_align === 'top' ? g : height - h - g) - bounds.y * vp.zoom;
    }
    return { x, y, zoom: vp.zoom };
}

/**
 * Fit to view with the app's settings. Use inside a ReactFlowProvider. `maxZoom` overrides the
 * setting where a canvas has its own reason for a different ceiling (geographic mode).
 *
 * Unlike React Flow's own fitView, which queues itself until the nodes are measured, this sets the
 * viewport directly - so it checks the canvas is ready first and returns whether it fitted. A call
 * too early (no size yet, no nodes, nodes not measured, or `requireNode` not on the canvas yet)
 * does nothing and returns false; {@link fitWhenReady} retries it.
 */
export function useFitMap(fit: MapFit | undefined, opts: { maxZoom?: number } = {}) {
    const rf = useReactFlow();
    const store = useStoreApi();
    const highContrast = useContrast() === 'high';
    const { maxZoom } = opts;

    return useCallback(
        (o: { duration?: number; requireNode?: string } = {}): boolean => {
            const { width, height, minZoom, nodeLookup } = store.getState();
            if (!width || !height) return false;
            if (o.requireNode !== undefined && !nodeLookup.has(o.requireNode)) return false;
            const nodes = rf.getNodes().filter((n) => !n.hidden);
            if (nodes.length === 0) return false;
            const measured = nodes.every((n) => {
                const m = nodeLookup.get(n.id)?.measured;
                return !!m?.width && !!m?.height;
            });
            if (!measured) return false;
            const vp = fitViewport(rf.getNodesBounds(nodes), width, height, fit, highContrast, minZoom, maxZoom);
            void rf.setViewport(vp, { duration: o.duration });
            return true;
        },
        [rf, store, fit, highContrast, maxZoom],
    );
}

/**
 * Try `attempt` (a fit) after `delay` ms, then every 100 ms until it succeeds or about 4 s pass,
 * calling `onDone` once it does. Returns a cancel function for an effect's cleanup.
 */
export function fitWhenReady(attempt: () => boolean, onDone: () => void = () => {}, delay = 60): () => void {
    let tries = 0;
    let timer = window.setTimeout(function tick() {
        if (attempt()) {
            onDone();
            return;
        }
        if (++tries < 40) timer = window.setTimeout(tick, 100);
    }, delay);
    return () => window.clearTimeout(timer);
}
