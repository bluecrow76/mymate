import { useEffect, useMemo, useRef, useState } from 'react';
import { CaretDown, CaretRight, X } from '@phosphor-icons/react';
import { EVENT_RANGES, useDeviceAvailability, type AvailabilityMarker, type AvailabilityOutage, type EventRange } from '../api/devicePage';
import { fmtDuration, fmtStamp } from '../lib/format';

/**
 * The Events tab's availability strip: one bar across the tab's range, green while the device
 * was up and red while it was down, with markers above it for alerts firing, config changes,
 * upgrades and reboots, and the uptime for the range. The range picker here also drives the list
 * below (EventsTab), so the two always cover the same stretch.
 *
 * Plain positioned divs rather than SVG: the strip is a handful of boxes and the markers are real
 * buttons (hover on a mouse, tap on a phone, focus from the keyboard). Markers that would sit on
 * top of each other are drawn as one group whose tooltip lists them all.
 *
 * Wide screens put the uptime to the right of the strip; phones move it under the legend.
 */

type MarkerType = AvailabilityMarker['type'];

// Event-type colours: the house categorical palette (OutageHistogram's PALETTE, validated for
// CVD separation and contrast on the dark and light surfaces), one fixed slot per type.
// Exported so the event list's icons wear the same colour as their markers.
export const MARKER_COLOURS: Record<MarkerType, string> = { alert: '#c98500', backup: '#3987e5', upgrade: '#d55181', reboot: '#199e70' };

const MARKERS: Record<MarkerType, { label: string; color: string; shape: string; w: number }> = {
    alert: { label: 'Alert fired', color: MARKER_COLOURS.alert, shape: 'rounded-[1px]', w: 4 },
    backup: { label: 'Config changes', color: MARKER_COLOURS.backup, shape: 'rotate-45 rounded-[1px]', w: 10 },
    upgrade: { label: 'Upgrades', color: MARKER_COLOURS.upgrade, shape: 'rounded-[2px]', w: 10 },
    reboot: { label: 'Reboots', color: MARKER_COLOURS.reboot, shape: 'rounded-full', w: 10 },
};
const MARKER_ORDER: MarkerType[] = ['alert', 'backup', 'upgrade', 'reboot'];

const UP = 'bg-emerald-500/55';
const DOWN = 'bg-rose-500';
const UNMEASURED = 'bg-white/[0.06]';

const GROUP_PX = 12; // markers closer than this share one group
const TIP_W = 248;

type Tip =
    | { kind: 'markers'; key: string; x: number; items: AvailabilityMarker[] }
    | { kind: 'outage'; key: string; x: number; outage: AvailabilityOutage };

interface Group {
    key: string;
    x: number; // px from the strip's left edge
    types: MarkerType[];
    items: AvailabilityMarker[];
}

/** Tick spacing per range: [step, unit]. Days are counted on the viewer's clock. */
const TICKS: Record<EventRange, [number, 'h' | 'd']> = { '12h': [2, 'h'], '24h': [4, 'h'], '7d': [1, 'd'], '30d': [5, 'd'], '90d': [14, 'd'] };

function ticks(range: EventRange, from: number, to: number): { t: number; label: string }[] {
    const [step, unit] = TICKS[range];
    const out: { t: number; label: string }[] = [];
    const d = new Date(from);
    d.setMinutes(0, 0, 0);
    if (unit === 'd') d.setHours(0);
    while (d.getTime() <= to && out.length < 40) {
        const t = d.getTime();
        const ok = unit === 'h' ? d.getHours() % step === 0 : Math.round(t / 86_400_000 - d.getTimezoneOffset() / 1440) % step === 0;
        if (t >= from && ok) {
            out.push({
                t,
                label: unit === 'h' ? d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : d.toLocaleDateString([], { month: 'short', day: 'numeric' }),
            });
        }
        if (unit === 'h') d.setHours(d.getHours() + 1);
        else d.setDate(d.getDate() + 1);
    }
    return out;
}

function Shape({ type, className = '' }: { type: MarkerType; className?: string }) {
    const m = MARKERS[type];
    return <span aria-hidden className={`block h-2.5 ${m.shape} ${className}`} style={{ width: m.w, backgroundColor: m.color }} />;
}

export function AvailabilityStrip({
    deviceId,
    range,
    onRange,
    collapsed,
    onCollapsed,
}: {
    deviceId: number;
    range: EventRange;
    onRange: (r: EventRange) => void;
    collapsed: boolean;
    onCollapsed: (c: boolean) => void;
}) {
    const { data, isLoading, isError } = useDeviceAvailability(deviceId, range);
    const trackRef = useRef<HTMLDivElement>(null);
    const [width, setWidth] = useState(0);
    const [hover, setHover] = useState<Tip | null>(null);
    const [pinned, setPinned] = useState<Tip | null>(null);
    const tip = pinned ?? hover;

    useEffect(() => {
        const el = trackRef.current;
        if (!el) return;
        const ro = new ResizeObserver(() => setWidth(el.clientWidth));
        ro.observe(el);
        setWidth(el.clientWidth);
        return () => ro.disconnect();
    }, [collapsed, data === undefined]);

    // a new range or device closes any open tooltip
    useEffect(() => {
        setPinned(null);
        setHover(null);
    }, [range, deviceId]);

    const from = data ? Date.parse(data.from) : 0;
    const to = data ? Date.parse(data.to) : 1;
    const span = Math.max(1, to - from);
    const pct = (t: number) => Math.min(100, Math.max(0, ((t - from) / span) * 100));
    const px = (t: number) => (pct(t) / 100) * width;

    const groups = useMemo<Group[]>(() => {
        if (!data || width === 0) return [];
        const out: Group[] = [];
        for (const m of data.markers) {
            const x = px(Date.parse(m.at));
            const last = out[out.length - 1];
            if (last && x - last.x < GROUP_PX) {
                last.items.push(m);
                if (!last.types.includes(m.type)) last.types.push(m.type);
            } else {
                out.push({ key: m.id, x, types: [m.type], items: [m] });
            }
        }
        return out;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data, width]);

    const tickList = useMemo(() => (data ? ticks(range, from, to) : []), [data, range, from, to]);
    // keep labels apart on a narrow strip: drop every other one until they fit
    const shownTicks = useMemo(() => {
        let list = tickList;
        while (list.length > 2 && width > 0 && width / list.length < 56) list = list.filter((_, i) => i % 2 === 0);
        return list;
    }, [tickList, width]);

    const measuredPct = data ? pct(Date.parse(data.measured_from)) : 0;
    const downNow = data?.outages.some((o) => o.open) ?? false;
    const uptime = data?.uptime_pct ?? null;

    const toggle = (t: Tip) => setPinned((p) => (p?.key === t.key ? null : t));

    const rangePicker = (
        <div className="flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10" role="group" aria-label="Time range">
            {EVENT_RANGES.map((r) => (
                <button
                    key={r}
                    type="button"
                    aria-pressed={r === range}
                    onClick={() => onRange(r)}
                    className={`rounded-full px-2.5 py-0.5 text-[11px] font-medium transition-colors duration-200 ${
                        r === range ? 'bg-white/10 text-white/90 ring-1 ring-white/15' : 'text-white/45 hover:text-white/75'
                    }`}
                >
                    {r}
                </button>
            ))}
        </div>
    );

    const stats = (
        <>
            <div className="flex items-baseline gap-1.5 sm:justify-end">
                <span className="font-mono text-xl font-medium tabular-nums text-white">{uptime === null ? '-' : uptime >= 100 ? '100%' : `${uptime.toFixed(2)}%`}</span>
                <span className="text-xs text-white/55">up</span>
            </div>
            <p className="text-[11px] text-white/45">
                {downNow ? <span className="font-medium text-rose-300">Down now - </span> : null}
                {data && data.outage_count > 0
                    ? `${data.outage_count} ${data.outage_count === 1 ? 'outage' : 'outages'}, ${fmtDuration(data.down_s)} down`
                    : 'No outages'}
            </p>
        </>
    );

    return (
        <section className="rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
            <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5">
                <button type="button" onClick={() => onCollapsed(!collapsed)} aria-expanded={!collapsed} className="flex items-center gap-2 text-left text-xs font-medium text-white/75 hover:text-white">
                    {collapsed ? <CaretRight className="h-3.5 w-3.5" /> : <CaretDown className="h-3.5 w-3.5" />}
                    Availability
                    <span className="font-normal text-white/40">last {range}</span>
                </button>
                {rangePicker}
            </div>

            {!collapsed && (
                <div className="px-4 pb-3.5">
                    {isLoading && !data ? (
                        <div className="h-16 animate-pulse rounded-lg bg-white/[0.03]" />
                    ) : isError || !data ? (
                        <p className="py-4 text-xs text-white/40">Couldn't load availability for this range.</p>
                    ) : (
                        <div className="grid grid-cols-1 gap-x-5 sm:grid-cols-[minmax(0,1fr)_auto]">
                            <div className="relative min-w-0" onMouseLeave={() => setHover(null)}>
                                {/* markers */}
                                <div className="relative mb-1.5 h-[18px]">
                                    {groups.map((g) => {
                                        const shapes = g.types.slice(0, 3);
                                        const groupW = shapes.length * 12 + (g.types.length > 3 ? 14 : 0);
                                        const left = Math.min(Math.max(0, g.x - 5), Math.max(0, width - groupW));
                                        const t: Tip = { kind: 'markers', key: g.key, x: g.x, items: g.items };
                                        return (
                                            <button
                                                key={g.key}
                                                type="button"
                                                aria-label={g.items.map((m) => m.title).join('; ')}
                                                onMouseEnter={() => setHover(t)}
                                                onFocus={() => setHover(t)}
                                                onBlur={() => setHover(null)}
                                                onClick={() => toggle(t)}
                                                className="absolute -top-1 flex h-[26px] items-center gap-0.5 px-0.5"
                                                style={{ left: left - 2 }}
                                            >
                                                {shapes.map((type) => (
                                                    <span key={type} className="grid w-[11px] place-items-center">
                                                        <Shape type={type} className="ring-2 ring-[var(--color-surface)]" />
                                                    </span>
                                                ))}
                                                {g.types.length > 3 && <span className="text-[9px] text-white/50">+{g.types.length - 3}</span>}
                                                {g.items.length > 1 && g.types.length <= 3 && <span className="ml-0.5 text-[9px] tabular-nums text-white/45">{g.items.length}</span>}
                                            </button>
                                        );
                                    })}
                                </div>

                                {/* the strip */}
                                <div ref={trackRef} className={`relative h-6 overflow-hidden rounded-md ${UNMEASURED}`}>
                                    <div className={`absolute inset-y-0 right-0 ${UP}`} style={{ left: `${measuredPct}%` }} />
                                    {data.outages.map((o) => {
                                        const t: Tip = { kind: 'outage', key: `o${o.id}`, x: px(Date.parse(o.start)), outage: o };
                                        return (
                                            <button
                                                key={o.id}
                                                type="button"
                                                aria-label={`Down for ${fmtDuration(o.duration_s)}, from ${fmtStamp(Date.parse(o.started_at))}`}
                                                onMouseEnter={() => setHover(t)}
                                                onFocus={() => setHover(t)}
                                                onBlur={() => setHover(null)}
                                                onClick={() => toggle(t)}
                                                className={`absolute inset-y-0 ${DOWN} hover:brightness-125`}
                                                style={{ left: `${pct(Date.parse(o.start))}%`, width: `max(3px, ${pct(Date.parse(o.end)) - pct(Date.parse(o.start))}%)` }}
                                            />
                                        );
                                    })}
                                </div>

                                {/* time axis */}
                                <div className="relative h-[18px]">
                                    {shownTicks.map((k) => {
                                        const x = pct(k.t);
                                        return (
                                            <span key={k.t} className="absolute top-1 whitespace-nowrap text-[10px] text-white/45" style={{ left: `${x}%`, transform: `translateX(${x > 94 ? '-100%' : x < 4 ? '0' : '-50%'})` }}>
                                                {k.label}
                                            </span>
                                        );
                                    })}
                                </div>

                                {tip && <TipCard tip={tip} width={width} pinned={pinned !== null} onClose={() => setPinned(null)} />}
                            </div>

                            <div className="order-last mt-3 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 border-t border-white/[0.06] pt-3 sm:order-none sm:col-start-2 sm:row-start-1 sm:mt-0 sm:block sm:self-end sm:border-0 sm:pb-5 sm:pt-0 sm:text-right">
                                {stats}
                            </div>

                            <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1.5 text-[11px] text-white/55 sm:col-start-1">
                                <span className="inline-flex items-center gap-1.5">
                                    <span className={`h-2 w-3.5 rounded-sm ${UP}`} /> Up
                                </span>
                                <span className="inline-flex items-center gap-1.5">
                                    <span className={`h-2 w-3.5 rounded-sm ${DOWN}`} /> Down
                                </span>
                                {measuredPct > 0 && (
                                    <span className="inline-flex items-center gap-1.5">
                                        <span className={`h-2 w-3.5 rounded-sm ${UNMEASURED} ring-1 ring-white/10`} /> Not monitored yet
                                    </span>
                                )}
                                {MARKER_ORDER.map((type) => (
                                    <span key={type} className="inline-flex items-center gap-1.5">
                                        <Shape type={type} /> {MARKERS[type].label}
                                    </span>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            )}
        </section>
    );
}

function TipCard({ tip, width, pinned, onClose }: { tip: Tip; width: number; pinned: boolean; onClose: () => void }) {
    const w = Math.min(TIP_W, Math.max(160, width));
    const left = Math.min(Math.max(0, tip.x - 16), Math.max(0, width - w));
    const MAX = 6;
    return (
        <div
            role="tooltip"
            className="absolute top-[52px] z-10 rounded-xl bg-[var(--color-surface-2)] px-3 py-2 text-[11px] leading-relaxed text-white/85 shadow-lg ring-1 ring-white/15"
            style={{ left, width: w }}
        >
            {pinned && (
                <button type="button" onClick={onClose} aria-label="Close" className="absolute right-1.5 top-1.5 rounded p-0.5 text-white/45 hover:text-white/80">
                    <X className="h-3 w-3" />
                </button>
            )}
            {tip.kind === 'outage' ? (
                <>
                    <p className="pr-4 font-semibold">{tip.outage.open ? `Down for ${fmtDuration(tip.outage.duration_s)} so far` : `Down for ${fmtDuration(tip.outage.duration_s)}`}</p>
                    <p className="font-mono text-white/55">
                        {fmtStamp(Date.parse(tip.outage.started_at))}
                        {tip.outage.ended_at ? ` - ${fmtStamp(Date.parse(tip.outage.ended_at))}` : ' - still down'}
                    </p>
                    {tip.outage.cause && <p className="text-white/55">{tip.outage.cause}</p>}
                </>
            ) : (
                <ul className="space-y-1.5 pr-4">
                    {tip.items.slice(0, MAX).map((m) => (
                        <li key={m.id} className="flex gap-2">
                            <span className="mt-1 grid w-2.5 shrink-0 place-items-center">
                                <Shape type={m.type} />
                            </span>
                            <span className="min-w-0">
                                <span className="block">{m.title}</span>
                                <span className="block font-mono text-white/50">{fmtStamp(Date.parse(m.at))}</span>
                                {m.detail && <span className="block truncate text-white/50" title={m.detail}>{m.detail}</span>}
                            </span>
                        </li>
                    ))}
                    {tip.items.length > MAX && <li className="text-white/50">and {tip.items.length - MAX} more in the list below</li>}
                </ul>
            )}
        </div>
    );
}
