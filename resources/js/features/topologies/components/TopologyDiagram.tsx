import { useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Minus, Plus } from '@phosphor-icons/react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import type { CheckedDevice } from '../api/topologies';
import { buildTree, nodeName, type TreeNode } from '../lib/tree';
import { ResultPill } from './ResultPill';

const W = 184;
const H = 66;
const GAP_X = 18;
const GAP_Y = 74;
/** More childless devices than this under one parent stand in a column instead of a row. */
const ROW_MAX = 3;
const STACK_GAP = 24;
const INDENT = 22;
const ZOOMS = [0.4, 0.55, 0.7, 0.85, 1];

interface Box {
    node: TreeNode;
    x: number;
    y: number;
    up: Box | null;
    /** In a column under its parent, joined to a line down the column's left side. */
    stacked: boolean;
}

/**
 * Each parent centred over its children. A lot of childless ones go in a column, or a switch with
 * fourteen phones would push everything else off the screen.
 */
function layout(tree: TreeNode[]): { boxes: Box[]; width: number; height: number } {
    const boxes: Box[] = [];
    let next = 0;
    let bottom = 0;
    const put = (node: TreeNode, y: number, up: Box | null): Box => {
        const box: Box = { node, x: 0, y, up, stacked: false };
        boxes.push(box);
        bottom = Math.max(bottom, y + H);
        const below = y + H + GAP_Y;
        const leaves = node.children.filter((c) => c.children.length === 0);
        const stack = leaves.length > ROW_MAX ? leaves : [];
        const kids: Box[] = [];
        if (stack.length > 0) {
            const x = next;
            stack.forEach((c, i) => {
                const top = below + i * (H + STACK_GAP);
                boxes.push({ node: c, x: x + INDENT, y: top, up: box, stacked: true });
                bottom = Math.max(bottom, top + H);
            });
            next += INDENT + W + GAP_X;
            // The column hangs under the parent's middle like any other child.
            kids.push({ node, x: x + INDENT - W / 2 - INDENT / 2, y: below, up: null, stacked: false });
        }
        for (const c of node.children) if (!stack.includes(c)) kids.push(put(c, below, box));
        if (stack.length > 0 && kids.length === 1) {
            box.x = kids[0].x + W / 2 + INDENT / 2;
        } else if (kids.length === 0) {
            box.x = next;
            next += W + GAP_X;
        } else {
            box.x = (kids[0].x + kids[kids.length - 1].x) / 2;
        }
        return box;
    };
    tree.forEach((n) => put(n, 0, null));
    return { boxes, width: Math.max(W, next - GAP_X), height: bottom };
}

/** The line to a device's place: how sure that place is, and whether it's what's recorded. */
function lineLook(d: CheckedDevice): { cls: string; dash?: string } {
    if (d.result === 'wrong') return { cls: 'stroke-emerald-400' };
    if (d.result === 'incomplete') return { cls: 'stroke-amber-400' };
    return d.result === 'unverified' ? { cls: 'stroke-white/35', dash: '5 5' } : { cls: 'stroke-white/35' };
}

const KEY: { cls: string; dash?: string; text: string }[] = [
    { cls: 'stroke-white/35', text: 'Verified' },
    { cls: 'stroke-emerald-400', text: 'Found, but recorded elsewhere' },
    { cls: 'stroke-amber-400', text: 'Incomplete' },
    { cls: 'stroke-rose-400', dash: '5 5', text: 'Where the selected device is recorded, but not found' },
    { cls: 'stroke-white/35', dash: '5 5', text: "Can't verify" },
];

/** The network as found, drawn as boxes and lines. Selecting a wrong device also draws where it's recorded. */
export function TopologyDiagram({ devices, selected, onSelect }: { devices: CheckedDevice[]; selected: number | null; onSelect: (id: number) => void }) {
    const [open, setOpen] = useState<ReadonlySet<string>>(new Set());
    const { boxes, width, height } = useMemo(() => layout(buildTree(devices, open)), [devices, open]);
    const [zoom, setZoom] = useState(() => (width > 4000 ? 1 : width > 1800 ? 2 : ZOOMS.length - 1));
    const scale = ZOOMS[zoom];
    // Open on the top of the network, which on a wide diagram isn't at its left edge.
    const pane = useRef<HTMLDivElement>(null);
    const rootX = (boxes[0]?.x ?? 0) + W / 2;
    useLayoutEffect(() => {
        if (pane.current) pane.current.scrollLeft = rootX * scale - pane.current.clientWidth / 2 + 24;
        // eslint-disable-next-line react-hooks/exhaustive-deps -- only on opening and zooming, not when a run is unfolded
    }, [scale]);
    const boxOf = useMemo(() => new Map(boxes.filter((b) => !b.node.group).map((b) => [b.node.device.id, b])), [boxes]);

    // Several lines share the way out of a parent; the plain ones go under the coloured ones.
    const byColour = useMemo(() => {
        const rank = (b: Box) => ['wrong', 'incomplete'].includes(b.node.device.result) ? 1 : 0;
        return [...boxes].sort((a, b) => rank(a) - rank(b));
    }, [boxes]);

    // Where the selected device's wrong record says it is. One at a time: they cross everything.
    const wrong = boxes.flatMap((b) => {
        const d = b.node.device;
        if (b.node.group || d.id !== selected || d.result !== 'wrong') return [];
        const said = d.problems.includes('link') ? d.recorded.links[0]?.device?.id : d.problems.includes('parent') ? d.recorded.parent?.id : undefined;
        const to = said !== undefined ? boxOf.get(said) : undefined;
        return to ? [{ from: to, to: b }] : [];
    });

    const zoomBtn = 'grid h-8 w-8 place-items-center rounded-lg text-white/70 hover:text-white disabled:opacity-40';
    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <ul className="flex flex-wrap gap-x-5 gap-y-1 text-xs text-white/70">
                    {KEY.map((k) => (
                        <li key={k.text} className="flex items-center gap-2">
                            <svg width="26" height="4" aria-hidden="true"><line x1="0" y1="2" x2="26" y2="2" strokeWidth="2" strokeDasharray={k.dash} className={k.cls} /></svg>
                            {k.text}
                        </li>
                    ))}
                </ul>
                <div role="group" aria-label="Zoom" className="flex items-center rounded-xl bg-white/[0.04] ring-1 ring-white/10">
                    <button type="button" aria-label="Zoom out" disabled={zoom === 0} onClick={() => setZoom(zoom - 1)} className={zoomBtn}><Minus className="h-4 w-4" /></button>
                    <span className="w-10 text-center text-xs text-white/70">{Math.round(scale * 100)}%</span>
                    <button type="button" aria-label="Zoom in" disabled={zoom === ZOOMS.length - 1} onClick={() => setZoom(zoom + 1)} className={zoomBtn}><Plus className="h-4 w-4" /></button>
                </div>
            </div>
            <div ref={pane} tabIndex={0} role="region" aria-label="Topology diagram" className="max-h-[75vh] overflow-auto rounded-2xl bg-white/[0.02] p-6 ring-1 ring-white/[0.06]">
                <div className="mx-auto" style={{ width: width * scale, height: height * scale }}>
                    <div className="relative origin-top-left" style={{ width, height, transform: `scale(${scale})` }}>
                        <svg width={width} height={height} className="absolute inset-0 overflow-visible" fill="none" strokeWidth="2" aria-hidden="true">
                            {/* A column's shared line is plain: only each device's own short line says how it fared. */}
                            {[...new Map(boxes.filter((b) => b.up && b.stacked).map((b) => [b.up, b])).values()].map((last) => {
                                const up = last.up!;
                                return <path key={`c${last.node.key}`} d={`M${up.x + W / 2} ${up.y + H}V${up.y + H + GAP_Y / 2}H${last.x - INDENT / 2}V${last.y + H / 2}`} className="stroke-white/35" />;
                            })}
                            {byColour.map((b) => {
                                if (!b.up) return null;
                                const [x1, y1, x2, y2] = [b.up.x + W / 2, b.up.y + H, b.x + W / 2, b.y];
                                const look = lineLook(b.node.device);
                                const mid = b.up.y + H + GAP_Y / 2;
                                const d = b.stacked
                                    ? `M${b.x - INDENT / 2} ${b.y + H / 2}H${b.x}`
                                    : `M${x1} ${y1}V${mid}H${x2}V${y2}`;
                                return <path key={b.node.key} d={d} strokeDasharray={look.dash} className={look.cls} />;
                            })}
                            {wrong.map(({ from, to }) => (
                                <path
                                    key={`w${to.node.key}`}
                                    d={`M${from.x + W / 2 + 30} ${from.y + H}C${from.x + W / 2 + 30} ${from.y + H + 60} ${to.x + W - 24} ${to.y - 60} ${to.x + W - 24} ${to.y}`}
                                    strokeDasharray="5 5"
                                    className="stroke-rose-400"
                                />
                            ))}
                        </svg>
                        {boxes.map((b) => {
                            const d = b.node.device;
                            const port = !b.node.group && b.up && d.found?.device.id === b.up.node.device.id ? d.found.port : null;
                            const on = !b.node.group && selected === d.id;
                            return (
                                <div key={b.node.key} className="absolute" style={{ left: b.x, top: b.y, width: W, height: H }}>
                                    {port && (
                                        <span className={`absolute truncate font-mono text-[11px] text-white/70 ${b.stacked ? '-top-[17px] left-0 max-w-[170px]' : '-top-[22px] left-1/2 max-w-[84px] translate-x-1.5'}`} title={port}>{port}</span>
                                    )}
                                    <button
                                        type="button"
                                        title={nodeName(b.node)}
                                        aria-expanded={b.node.group ? open.has(b.node.key) : undefined}
                                        onClick={() => {
                                            if (!b.node.group) return onSelect(d.id);
                                            const next = new Set(open);
                                            if (!next.delete(b.node.key)) next.add(b.node.key);
                                            setOpen(next);
                                        }}
                                        className={`flex h-full w-full flex-col items-start justify-center gap-1.5 rounded-xl bg-surface-2 px-2.5 text-left ring-1 transition ${on ? 'ring-2 ring-emerald-400' : 'ring-white/15 hover:ring-white/40'}`}
                                    >
                                        <span className="flex w-full min-w-0 items-center gap-2">
                                            <DeviceTypeBadge type={d.device_type} className="h-5 w-8" />
                                            <span className="truncate text-[13px] font-semibold text-white">{nodeName(b.node)}</span>
                                        </span>
                                        <ResultPill device={d} />
                                    </button>
                                </div>
                            );
                        })}
                    </div>
                </div>
            </div>
        </div>
    );
}
