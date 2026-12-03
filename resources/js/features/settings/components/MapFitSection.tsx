import { useEffect, useState } from 'react';
import { CornersOut } from '@phosphor-icons/react';
import { useMapFitSettings, useUpdateMapFitSettings, type MapFitSets } from '../api/mapFit';
import { DEFAULT_MAP_FIT, type GapUnit, type MapFit } from '../../topology/lib/fitMap';
import { pushToast } from '../../../lib/toast';

const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';
const numField =
    'w-24 shrink-0 rounded-xl bg-white/[0.03] px-3 py-2 text-right text-sm tabular-nums text-white ring-1 ring-white/10 ' +
    'outline-none transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';
const bad = ' ring-2 ring-rose-500/60';
const hint = 'mt-1 text-xs text-white/40';
const err = 'mt-1 text-xs text-rose-300';

type SetKey = 'map' | 'wall' | 'geo';
type NumKey = 'padding' | 'padding_high_contrast' | 'vertical_gap' | 'horizontal_gap' | 'max_zoom';
/** A set being edited: numbers kept as typed, so a half-typed value doesn't jump. */
type Draft = Omit<MapFit, NumKey> & Record<NumKey, string>;
type Drafts = { map: Draft; wall: Draft | null; geo: Draft | null };

const TABS: [SetKey, string][] = [['map', 'Map page'], ['wall', 'Wallboards'], ['geo', 'Geographic mode']];
const LIMITS = { padding: [0, 100], max_zoom: [50, 400], pct: [0, 50], px: [0, 400] } as const;

function toDraft(f: MapFit): Draft {
    return {
        ...f,
        padding: String(f.padding), padding_high_contrast: String(f.padding_high_contrast),
        vertical_gap: String(f.vertical_gap), horizontal_gap: String(f.horizontal_gap), max_zoom: String(f.max_zoom ?? 200),
    };
}

function toDrafts(s: MapFitSets): Drafts {
    return { map: toDraft(s.map), wall: s.wall ? toDraft(s.wall) : null, geo: s.geo ? toDraft(s.geo) : null };
}

/** A whole number in range, or null. */
function whole(raw: string, [lo, hi]: readonly [number, number]): number | null {
    const v = Number(raw.trim());
    return raw.trim() !== '' && Number.isInteger(v) && v >= lo && v <= hi ? v : null;
}

const gapRange = (unit: GapUnit) => (unit === 'px' ? LIMITS.px : LIMITS.pct);

/** The draft as numbers, or null if anything is out of range. */
function parse(d: Draft, withMaxZoom: boolean): MapFit | null {
    const padding = whole(d.padding, LIMITS.padding);
    const paddingHc = whole(d.padding_high_contrast, LIMITS.padding);
    const maxZoom = withMaxZoom ? whole(d.max_zoom, LIMITS.max_zoom) : 200;
    const gap = (align: string, unit: GapUnit, raw: string) => (align === 'centre' || unit === 'padding' ? 0 : whole(raw, gapRange(unit)));
    const vGap = gap(d.vertical_align, d.vertical_gap_unit, d.vertical_gap);
    const hGap = gap(d.horizontal_align, d.horizontal_gap_unit, d.horizontal_gap);
    if (padding === null || paddingHc === null || maxZoom === null || vGap === null || hGap === null) return null;
    const fit: MapFit = { ...d, padding, padding_high_contrast: paddingHc, vertical_gap: vGap, horizontal_gap: hGap, max_zoom: maxZoom };
    if (!withMaxZoom) delete fit.max_zoom;
    return fit;
}

function Pills<T extends string>({ value, options, onChange, label, disabled }: { value: T; options: [T, string][]; onChange: (v: T) => void; label: string; disabled?: boolean }) {
    return (
        <div role="radiogroup" aria-label={label} className="inline-flex shrink-0 flex-wrap rounded-full bg-white/[0.04] p-[3px] ring-1 ring-white/10">
            {options.map(([v, text]) => (
                <button
                    key={v}
                    type="button"
                    role="radio"
                    aria-checked={value === v}
                    disabled={disabled}
                    onClick={() => onChange(v)}
                    className={`whitespace-nowrap rounded-full px-3 py-1.5 text-[13px] transition ${value === v ? 'bg-emerald-500/20 text-white ring-1 ring-emerald-400/45' : 'text-white/50 hover:text-white/80'}`}
                >
                    {text}
                </button>
            ))}
        </div>
    );
}

function NumRow({ label, value, onChange, range, unit, help, disabled }: {
    label: string; value: string; onChange: (v: string) => void; range: readonly [number, number]; unit: string; help: string; disabled?: boolean;
}) {
    const ok = disabled || whole(value, range) !== null;
    return (
        <div>
            <label className="flex items-center justify-between gap-4">
                <span className="min-w-0 flex-1 text-sm text-white/70">{label} ({unit})</span>
                <input type="number" min={range[0]} max={range[1]} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)} className={numField + (ok ? '' : bad)} />
            </label>
            <p className={ok ? hint : err}>{ok ? help : `A whole number from ${range[0]} to ${range[1]}.`}</p>
        </div>
    );
}

function GapBox({ dir, d, set, disabled }: { dir: 'vertical' | 'horizontal'; d: Draft; set: (patch: Partial<Draft>) => void; disabled: boolean }) {
    const unit = d[`${dir}_gap_unit`];
    const range = gapRange(unit);
    const canvas = dir === 'vertical' ? 'height' : 'width';
    return (
        <div className="mt-2 rounded-xl bg-emerald-500/[0.05] px-3 py-3 ring-1 ring-emerald-400/20">
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <span className="min-w-0 flex-1 text-sm text-white/70">{dir === 'vertical' ? 'Gap above or below' : 'Gap at the side'}</span>
                <Pills
                    label={dir === 'vertical' ? 'Gap above or below' : 'Gap at the side'}
                    value={unit}
                    disabled={disabled}
                    options={[['padding', 'Same as padding'], ['pct', '%'], ['px', 'px']]}
                    onChange={(v) => set({ [`${dir}_gap_unit`]: v, [`${dir}_gap`]: v === 'padding' ? '0' : v === 'pct' ? '5' : '24' } as Partial<Draft>)}
                />
            </div>
            {unit === 'padding' ? (
                <p className={hint}>The gap Fit to view leaves on the tight side, so it follows the padding.</p>
            ) : (
                <div className="mt-3">
                    <NumRow
                        label={unit === 'pct' ? `Share of the canvas ${canvas}` : 'Gap'}
                        unit={unit === 'pct' ? '%' : 'px'}
                        range={range}
                        disabled={disabled}
                        value={d[`${dir}_gap`]}
                        onChange={(v) => set({ [`${dir}_gap`]: v } as Partial<Draft>)}
                        help={unit === 'pct' ? 'Scales with the screen.' : 'The same on every screen.'}
                    />
                </div>
            )}
        </div>
    );
}

/**
 * Settings > Engine > Maps: how Fit to view frames a map, in three tabs - the Map page, logical
 * wallboards, and geographic mode (on the Map page and on geographic wallboards). The last two
 * follow the Map page until "Same as Map page" is switched off. Reset to defaults only fills the
 * card; nothing changes for anyone until Save.
 */
export function MapFitSection() {
    const { data } = useMapFitSettings();
    const update = useUpdateMapFitSettings();
    const [tab, setTab] = useState<SetKey>('map');
    const [drafts, setDrafts] = useState<Drafts>(() => ({ map: toDraft(DEFAULT_MAP_FIT), wall: null, geo: null }));
    const [note, setNote] = useState('');

    useEffect(() => {
        if (data) setDrafts(toDrafts(data.data));
    }, [data]);

    const inherits = tab !== 'map' && drafts[tab] === null;
    const d: Draft = drafts[tab] ?? drafts.map; // a following tab shows the Map page's values, greyed
    const set = (patch: Partial<Draft>) => {
        setNote('');
        setDrafts((x) => ({ ...x, [tab]: { ...(x[tab] ?? x.map), ...patch } }));
    };
    const toggleInherit = () => {
        setNote('');
        // Switching "Same as Map page" off starts from the Map page's current values.
        setDrafts((x) => ({ ...x, [tab]: x[tab] === null ? { ...x.map } : null }));
    };
    const fill = (raw: string) => {
        const p = Number(raw);
        return Number.isFinite(p) ? Math.round(100 / (1 + p / 100)) : 0;
    };

    const parsed = {
        map: parse(drafts.map, true),
        wall: drafts.wall ? parse(drafts.wall, true) : null,
        geo: drafts.geo ? parse(drafts.geo, false) : null,
    };
    const invalid = (k: SetKey) => drafts[k] !== null && parsed[k] === null;
    const valid = !TABS.some(([k]) => invalid(k));

    function save() {
        if (!valid || !parsed.map) return;
        update.mutate(
            { map: parsed.map, wall: parsed.wall, geo: parsed.geo },
            {
                onSuccess: () => {
                    setNote('');
                    pushToast({ title: 'Map settings saved', detail: 'Open maps pick it up on reload; wallboards within seconds.', tone: 'info' });
                },
                onError: () => pushToast({ title: "Couldn't save map settings", tone: 'down' }),
            },
        );
    }

    function reset() {
        setDrafts(toDrafts(data?.defaults ?? { map: DEFAULT_MAP_FIT, wall: null, geo: null }));
        setNote('Defaults loaded. Not saved yet: adjust them if you like, then Save map settings.');
    }

    const off = inherits; // the fields of a following tab are shown but not editable

    return (
        <section className={card}>
            <div className="mb-3 flex items-center gap-2">
                <CornersOut weight="light" className="h-4 w-4 shrink-0 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Maps</h2>
                    <p className="text-xs text-white/40">How Fit to view frames a map: the button, a map's first open and Tidy. For everyone; open maps pick up a change on reload, wallboards within seconds.</p>
                </div>
            </div>

            <div role="tablist" className="mb-4 flex gap-1 overflow-x-auto border-b border-white/[0.08]">
                {TABS.map(([k, label]) => (
                    <button
                        key={k}
                        type="button"
                        role="tab"
                        aria-selected={tab === k}
                        onClick={() => setTab(k)}
                        className={`-mb-px shrink-0 whitespace-nowrap border-b-2 px-2.5 py-2 text-[13px] transition ${tab === k ? 'border-emerald-500 text-white' : 'border-transparent text-white/50 hover:text-white/80'}`}
                    >
                        {label}
                        {k !== 'map' && drafts[k] === null && <span className="ml-1.5 rounded-full bg-white/[0.08] px-1.5 text-[11px] text-white/50">Same as Map page</span>}
                        {invalid(k) && <span className="ml-1.5 text-rose-300">•</span>}
                    </button>
                ))}
            </div>

            {tab !== 'map' && (
                <label className="mb-3 flex items-center justify-between gap-4 rounded-xl bg-white/[0.03] px-3 py-2.5 ring-1 ring-white/[0.08]">
                    <span className="min-w-0 flex-1 text-sm text-white/70">
                        Same as Map page
                        <span className="block text-xs text-white/40">{tab === 'wall' ? 'Logical wallboards. Geographic wallboards use the Geographic mode tab.' : 'Geographic mode on the Map page and on geographic wallboards.'}</span>
                    </span>
                    <button type="button" role="switch" aria-checked={inherits} onClick={toggleInherit} className={`relative h-[22px] w-10 shrink-0 rounded-full transition ${inherits ? 'bg-emerald-500' : 'bg-white/15'}`}>
                        <span className={`absolute top-[3px] h-4 w-4 rounded-full bg-white transition-all ${inherits ? 'left-[21px]' : 'left-[3px]'}`} />
                    </button>
                </label>
            )}

            <div className={`space-y-4 ${off ? 'pointer-events-none opacity-40' : ''}`} aria-disabled={off}>
                <NumRow label="Fit to view padding" unit="%" range={LIMITS.padding} disabled={off} value={d.padding} onChange={(v) => set({ padding: v })}
                    help={`The map fills about ${fill(d.padding)}% of the tighter direction.${tab === 'map' ? ' Default 30.' : ''}`} />
                <NumRow label="Fit to view padding, high contrast" unit="%" range={LIMITS.padding} disabled={off} value={d.padding_high_contrast} onChange={(v) => set({ padding_high_contrast: v })}
                    help={`About ${fill(d.padding_high_contrast)}% used.${tab === 'map' ? ' Default 8.' : ''}`} />

                <div>
                    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                        <span className="min-w-0 flex-1 text-sm text-white/70">Vertical fit alignment</span>
                        <Pills label="Vertical fit alignment" disabled={off} value={d.vertical_align} options={[['top', 'Top'], ['centre', 'Centred'], ['bottom', 'Bottom']]} onChange={(v) => set({ vertical_align: v })} />
                    </div>
                    <p className={hint}>
                        {d.vertical_align === 'centre' ? 'Spare height split evenly above and below. Default.'
                            : d.vertical_align === 'top' ? `The map sits ${tab === 'wall' ? 'near the top of the screen' : 'just under the toolbar'}; spare height goes below.`
                                : 'The map sits at the bottom; spare height goes above.'}
                    </p>
                    {d.vertical_align !== 'centre' && <GapBox dir="vertical" d={d} set={set} disabled={off} />}
                </div>

                <div>
                    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                        <span className="min-w-0 flex-1 text-sm text-white/70">Horizontal fit alignment</span>
                        <Pills label="Horizontal fit alignment" disabled={off} value={d.horizontal_align} options={[['left', 'Left'], ['centre', 'Centred'], ['right', 'Right']]} onChange={(v) => set({ horizontal_align: v })} />
                    </div>
                    <p className={hint}>
                        {d.horizontal_align === 'centre' ? 'Spare width split evenly left and right. Default.'
                            : `The map hugs the ${d.horizontal_align}; spare width goes to the ${d.horizontal_align === 'left' ? 'right' : 'left'}.`}
                    </p>
                    {d.horizontal_align !== 'centre' && <GapBox dir="horizontal" d={d} set={set} disabled={off} />}
                </div>

                {tab === 'geo' ? (
                    <p className="text-xs text-white/40">Maximum zoom: fixed at 4× in geographic mode, which keeps the basemap around street level.</p>
                ) : (
                    <NumRow label="Fit to view maximum zoom" unit="%" range={LIMITS.max_zoom} disabled={off} value={d.max_zoom} onChange={(v) => set({ max_zoom: v })}
                        help={`A map of a few devices stops at ${d.max_zoom}% instead of filling the screen.${tab === 'map' ? ' Default 200.' : ''}`} />
                )}
            </div>

            {note && <p role="status" className="mt-4 rounded-lg bg-emerald-500/[0.08] px-3 py-2 text-xs text-emerald-300 ring-1 ring-emerald-400/25">{note}</p>}

            <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
                <button type="button" onClick={reset} className="rounded-full px-4 py-1.5 text-[13px] text-white/70 ring-1 ring-white/15 transition hover:bg-white/5 hover:text-white">
                    Reset to defaults
                </button>
                <button
                    type="button"
                    onClick={save}
                    disabled={update.isPending || !valid}
                    className="rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {update.isPending ? 'Saving...' : 'Save map settings'}
                </button>
            </div>
        </section>
    );
}
