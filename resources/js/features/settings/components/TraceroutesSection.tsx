import { useState } from 'react';
import { Path } from '@phosphor-icons/react';
import { Toggle } from '../../../components/Toggle';
import { validationMessage } from '../../../lib/apiClient';
import { pushToast } from '../../../lib/toast';
import { useSaveTracerouteSettings, useTracerouteSettings, type TracerouteInput, type TracerouteView } from '../api/traceroutes';

const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';
const field =
    'w-full rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none [color-scheme:dark] ' +
    'transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';
const label = 'mb-1 block text-[10px] font-semibold uppercase tracking-wider text-white/45';

type Options = readonly (readonly [number, string])[];
const INTERVALS: Options = [
    [60, 'Every hour'],
    [180, 'Every 3 hours'],
    [360, 'Every 6 hours'],
    [720, 'Every 12 hours'],
    [1440, 'Every day'],
    [0, 'Only around alerts'],
];
const HEALTHY: Options = [
    [30, '30 days'],
    [90, '90 days'],
    [180, '180 days'],
    [365, '1 year'],
    [730, '2 years'],
    [0, 'Forever'],
];
const ALERTS: Options = [
    [90, '90 days'],
    [180, '180 days'],
    [400, '400 days'],
    [730, '2 years'],
    [0, 'Forever'],
];

const time = (iso: string) => new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const size = (bytes: number) => (bytes < 1024 * 1024 ? 'Under 1 MB' : `${Math.round(bytes / 1024 / 1024).toLocaleString()} MB`);

function status(v: TracerouteView): { on: boolean; title: string; text: string } {
    const n = v.figures.routers + v.figures.internet;
    if (!v.enabled) {
        return { on: false, title: 'Off', text: v.figures.last_run_at ? 'No new traces are taken. The stored ones can still be viewed.' : 'No traces are taken.' };
    }
    if (n === 0) return { on: false, title: 'On, but there’s nothing to trace', text: 'There are no routers, or Internet / Upstream devices with a public address.' };
    return {
        on: true,
        title: `Tracing ${n.toLocaleString()} ${n === 1 ? 'device' : 'devices'}`,
        text: v.figures.last_run_at ? `Last trace ${time(v.figures.last_run_at)}.` : 'The first traces are spread over the next 30 minutes.',
    };
}

function Choice({ name, value, options, onChange }: { name: string; value: number; options: Options; onChange: (v: number) => void }) {
    return (
        <label>
            <span className={label}>{name}</span>
            <select className={field} value={value} onChange={(e) => onChange(Number(e.target.value))}>
                {options.map(([v, text]) => (
                    <option key={v} value={v}>{text}</option>
                ))}
            </select>
        </label>
    );
}

function Figure({ name, value, sub }: { name: string; value: string; sub?: string }) {
    return (
        <div className="flex justify-between gap-4 text-[13px] leading-5">
            <dt className="shrink-0 text-white/55">{name}</dt>
            <dd className="min-w-0 text-right tabular-nums text-white">
                {value}
                {sub && <span className="block text-xs leading-4 text-white/50">{sub}</span>}
            </dd>
        </div>
    );
}

/** Stored traceroutes: whether, how often, and how long they're kept. */
export function TraceroutesSection() {
    const { data: v, isError } = useTracerouteSettings();
    const save = useSaveTracerouteSettings();
    const [draft, setDraft] = useState<Partial<TracerouteInput>>({});

    if (!v) {
        return (
            <section className={card}>
                <h2 className="text-sm font-bold text-white">Traceroutes</h2>
                <p className={`mt-1 text-xs ${isError ? 'text-rose-300' : 'text-white/40'}`}>{isError ? 'Couldn’t load these settings.' : 'Loading...'}</p>
            </section>
        );
    }

    const form: TracerouteInput = { enabled: v.enabled, interval_minutes: v.interval_minutes, healthy_days: v.healthy_days, alert_days: v.alert_days, ...draft };
    const dirty = (Object.keys(draft) as (keyof TracerouteInput)[]).some((k) => draft[k] !== v[k]);
    const set = <K extends keyof TracerouteInput>(k: K, value: TracerouteInput[K]) => setDraft((d) => ({ ...d, [k]: value }));
    const s = status(v);
    const f = v.figures;
    const devices = f.routers + f.internet;

    return (
        <section className={`${card} space-y-4`}>
            <div>
                <div className="flex items-center gap-2">
                    <Path weight="light" className="h-4 w-4 text-white/50" />
                    <h2 className="text-sm font-bold text-white">Traceroutes</h2>
                </div>
                <p className="mt-1 text-xs leading-relaxed text-white/45">Record the route to your devices, to see what changed when a connection slows down.</p>
            </div>

            <div role="status" className={`flex items-start gap-2.5 rounded-xl px-3 py-2.5 text-[13px] leading-5 ${s.on ? 'bg-emerald-400/10' : 'bg-white/[0.04]'}`}>
                <span className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${s.on ? 'bg-emerald-400' : 'bg-zinc-500'}`} />
                <div className="min-w-0">
                    <p className="font-semibold text-white">{s.title}</p>
                    <p className="text-white/70">{s.text}</p>
                </div>
            </div>

            <div className="flex items-center justify-between gap-4">
                <span className="text-sm text-white/75">Traceroutes</span>
                <Toggle checked={form.enabled} onChange={(x) => set('enabled', x)} label="Traceroutes" />
            </div>

            {form.enabled && (
                <div>
                    <Choice name="How often while healthy" value={form.interval_minutes} options={INTERVALS} onChange={(x) => set('interval_minutes', x)} />
                    <p className="mt-2 text-xs leading-relaxed text-white/50">
                        Traces routers, and Internet / Upstream devices with a public address. When one slows down, it’s also traced at the start, while the alert is open and after it recovers.
                        The alerts come from a connection health policy.
                    </p>
                </div>
            )}

            <div className="grid grid-cols-2 gap-4">
                <Choice name="Keep healthy routes for" value={form.healthy_days} options={HEALTHY} onChange={(x) => set('healthy_days', x)} />
                <Choice name="Keep alert traces for" value={form.alert_days} options={ALERTS} onChange={(x) => set('alert_days', x)} />
            </div>

            <div className="flex justify-end">
                <button
                    type="button"
                    disabled={!dirty || save.isPending}
                    onClick={() =>
                        save.mutate(form, {
                            onSuccess: () => {
                                setDraft({});
                                pushToast({ title: 'Traceroutes saved', tone: 'info' });
                            },
                            onError: (e) => pushToast({ title: 'Couldn’t save traceroutes', detail: validationMessage(e), tone: 'down' }),
                        })
                    }
                    className="rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {save.isPending ? 'Saving...' : 'Save'}
                </button>
            </div>

            {(v.enabled || f.last_run_at) && (
                <div className="border-t border-white/[0.08] pt-3.5">
                    <h3 className={label}>Figures</h3>
                    <dl className="mt-2 space-y-2">
                        {v.enabled && <Figure name="Devices traced" value={devices.toLocaleString()} sub={`${f.routers.toLocaleString()} routers and ${f.internet.toLocaleString()} internet`} />}
                        {v.enabled && <Figure name="Traces a day" value={v.interval_minutes ? Math.round((devices * 1440) / v.interval_minutes).toLocaleString() : 'Only around alerts'} sub={v.interval_minutes ? 'while healthy' : undefined} />}
                        <Figure name="Routes stored" value={f.routes.toLocaleString()} />
                        <Figure name="Traces kept in full" value={f.runs.toLocaleString()} />
                        <Figure name="Space used" value={size(f.bytes)} />
                    </dl>
                </div>
            )}
        </section>
    );
}
