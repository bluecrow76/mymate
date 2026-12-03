import { useEffect, useState } from 'react';
import { CornersOut } from '@phosphor-icons/react';
import { useMapFitSettings, useUpdateMapFitSettings } from '../api/mapFit';
import { DEFAULT_MAP_FIT, type MapFit } from '../../topology/lib/fitMap';
import { pushToast } from '../../../lib/toast';

const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';
const numField =
    'w-24 shrink-0 rounded-xl bg-white/[0.03] px-3 py-2 text-right text-sm tabular-nums text-white ring-1 ring-white/10 ' +
    'outline-none transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60 disabled:opacity-35';
const bad = ' ring-2 ring-rose-500/60';

type Field = 'padding' | 'padding_high_contrast' | 'top_gap' | 'max_zoom';
type Draft = Omit<MapFit, Field> & Record<Field, string>;

const RANGES: Record<Exclude<Field, 'top_gap'> | 'pct' | 'px', [number, number]> = {
    padding: [0, 100],
    padding_high_contrast: [0, 100],
    max_zoom: [50, 400],
    pct: [0, 50],
    px: [0, 400],
};

function toDraft(f: MapFit): Draft {
    return { ...f, padding: String(f.padding), padding_high_contrast: String(f.padding_high_contrast), top_gap: String(f.top_gap), max_zoom: String(f.max_zoom) };
}

/** A whole number in range, or null. */
function whole(raw: string, [lo, hi]: [number, number]): number | null {
    const v = Number(raw.trim());
    return raw.trim() !== '' && Number.isInteger(v) && v >= lo && v <= hi ? v : null;
}

function Pills<T extends string>({ value, options, onChange, label }: { value: T; options: [T, string][]; onChange: (v: T) => void; label: string }) {
    return (
        <div role="radiogroup" aria-label={label} className="inline-flex shrink-0 rounded-full bg-white/[0.04] p-[3px] ring-1 ring-white/10">
            {options.map(([v, text]) => (
                <button
                    key={v}
                    type="button"
                    role="radio"
                    aria-checked={value === v}
                    onClick={() => onChange(v)}
                    className={`whitespace-nowrap rounded-full px-3 py-1.5 text-[13px] transition ${value === v ? 'bg-emerald-500/20 text-white ring-1 ring-emerald-400/45' : 'text-white/50 hover:text-white/80'}`}
                >
                    {text}
                </button>
            ))}
        </div>
    );
}

/**
 * Settings > Engine > Maps: how Fit to view frames a map - the padding around the contents, centred
 * or at the top under the toolbar (with the gap above them), and the closest it zooms in. Applies to
 * the Fit to view button, a map's first open, Tidy, wallboards and geographic mode, for everyone.
 */
export function MapFitSection() {
    const { data } = useMapFitSettings();
    const update = useUpdateMapFitSettings();
    const [d, setD] = useState<Draft>(() => toDraft(DEFAULT_MAP_FIT));

    useEffect(() => {
        if (data) setD(toDraft(data));
    }, [data]);

    const set = <K extends keyof Draft>(k: K, v: Draft[K]) => setD((x) => ({ ...x, [k]: v }));
    const fill = (p: number) => Math.round(100 / (1 + p / 100));

    const padding = whole(d.padding, RANGES.padding);
    const paddingHc = whole(d.padding_high_contrast, RANGES.padding_high_contrast);
    const maxZoom = whole(d.max_zoom, RANGES.max_zoom);
    const gapRange = d.top_gap_unit === 'px' ? RANGES.px : RANGES.pct;
    const gap = d.top_gap_unit === 'sides' ? 0 : whole(d.top_gap, gapRange);
    const gapOk = d.align !== 'top' || gap !== null;
    const valid = padding !== null && paddingHc !== null && maxZoom !== null && gapOk;

    function save() {
        if (!valid) return;
        update.mutate(
            {
                padding: padding!, padding_high_contrast: paddingHc!, align: d.align,
                top_gap_unit: d.top_gap_unit, top_gap: gap ?? 0, max_zoom: maxZoom!,
            },
            {
                onSuccess: () => pushToast({ title: 'Map settings saved', detail: 'Open maps pick it up on reload.', tone: 'info' }),
                onError: () => pushToast({ title: "Couldn't save map settings", tone: 'down' }),
            },
        );
    }

    const hint = 'mt-1 text-xs text-white/40';
    const err = 'mt-1 text-xs text-rose-300';

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <CornersOut weight="light" className="h-4 w-4 shrink-0 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Maps</h2>
                    <p className="text-xs text-white/40">How Fit to view frames a map: the button, a map's first open, Tidy, wallboards and geographic mode. For everyone; open maps pick up a change on reload.</p>
                </div>
            </div>

            <div className="space-y-4">
                <div>
                    <label className="flex items-center justify-between gap-4">
                        <span className="min-w-0 flex-1 text-sm text-white/70">Fit to view padding (%)</span>
                        <input type="number" min={0} max={100} value={d.padding} onChange={(e) => set('padding', e.target.value)} className={numField + (padding === null ? bad : '')} />
                    </label>
                    <p className={padding === null ? err : hint}>{padding === null ? 'A whole number from 0 to 100.' : `The map fills about ${fill(padding)}% of the screen's width or height, whichever is tighter. Default 30.`}</p>
                </div>

                <div>
                    <label className="flex items-center justify-between gap-4">
                        <span className="min-w-0 flex-1 text-sm text-white/70">Fit to view padding, high contrast (%)</span>
                        <input type="number" min={0} max={100} value={d.padding_high_contrast} onChange={(e) => set('padding_high_contrast', e.target.value)} className={numField + (paddingHc === null ? bad : '')} />
                    </label>
                    <p className={paddingHc === null ? err : hint}>{paddingHc === null ? 'A whole number from 0 to 100.' : `Tighter for wall screens: about ${fill(paddingHc)}% used. Default 8.`}</p>
                </div>

                <div>
                    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                        <span className="min-w-0 flex-1 text-sm text-white/70">Fit alignment</span>
                        <Pills label="Fit alignment" value={d.align} options={[['centre', 'Centred'], ['top', 'Top']]} onChange={(v) => set('align', v)} />
                    </div>
                    <p className={hint}>{d.align === 'top' ? 'The map sits just under the toolbar, at the same zoom; spare space goes below it.' : 'Spare space is split evenly above and below the map. Default.'}</p>
                </div>

                {d.align === 'top' && (
                    <div className="-mx-3 rounded-xl bg-emerald-500/[0.05] px-3 py-3 ring-1 ring-emerald-400/20">
                        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                            <span className="min-w-0 flex-1 text-sm text-white/70">Gap above the map</span>
                            <Pills
                                label="Gap above the map"
                                value={d.top_gap_unit}
                                options={[['sides', 'Same as sides'], ['pct', '%'], ['px', 'px']]}
                                onChange={(v) => setD((x) => ({ ...x, top_gap_unit: v, top_gap: v === 'sides' ? '0' : v === 'pct' ? '5' : '24' }))}
                            />
                        </div>
                        {d.top_gap_unit !== 'sides' && (
                            <label className="mt-3 flex items-center justify-between gap-4">
                                <span className="min-w-0 flex-1 text-sm text-white/70">{d.top_gap_unit === 'pct' ? 'Gap, share of the canvas height (%)' : 'Gap, in pixels'}</span>
                                <input type="number" min={gapRange[0]} max={gapRange[1]} value={d.top_gap} onChange={(e) => set('top_gap', e.target.value)} className={numField + (gap === null ? bad : '')} />
                            </label>
                        )}
                        <p className={gap === null ? err : hint}>
                            {d.top_gap_unit === 'sides'
                                ? 'The same as the space Fit to view leaves at the left and right, so it follows the padding.'
                                : gap === null
                                    ? `A whole number from ${gapRange[0]} to ${gapRange[1]}.`
                                    : d.top_gap_unit === 'pct' ? 'Scales with the screen: more room on a taller one.' : 'The same on every screen, whatever its size.'}
                        </p>
                    </div>
                )}

                <div>
                    <label className="flex items-center justify-between gap-4">
                        <span className="min-w-0 flex-1 text-sm text-white/70">Fit to view maximum zoom (%)</span>
                        <input type="number" min={50} max={400} value={d.max_zoom} onChange={(e) => set('max_zoom', e.target.value)} className={numField + (maxZoom === null ? bad : '')} />
                    </label>
                    <p className={maxZoom === null ? err : hint}>{maxZoom === null ? 'A whole number from 50 to 400.' : `A map with only a few devices stops at ${maxZoom}% instead of filling the screen. Default 200. Geographic mode keeps its own limit.`}</p>
                </div>
            </div>

            <div className="mt-4 flex justify-end">
                <button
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
