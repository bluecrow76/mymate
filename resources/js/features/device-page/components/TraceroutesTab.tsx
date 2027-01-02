import { Fragment, useEffect, useRef, type ReactNode } from 'react';
import { ArrowRight } from '@phosphor-icons/react';
import { setView } from '../../../lib/shellStore';
import { pushToast } from '../../../lib/toast';
import { useCurrentUser } from '../../auth/api/auth';
import { useDeviceTraceroutes, useTraceNow, useTraceRun, type DeviceTraceroutes, type RouteHop, type TraceComparison, type TraceReason, type TraceSide } from '../api/traceroutes';
import { openDevicePage, setQuery } from '../lib/location';
import { actionBtn, Empty } from './ui';
import type { Device } from '../../../types';

const REASON: Record<TraceReason, string> = {
    scheduled: 'Scheduled',
    first: 'First trace',
    new_route: 'New route',
    alert_start: 'Alert started',
    alert_open: 'Alert still open',
    recovered: 'Recovered',
    manual: 'By hand',
};

const PRIVATE = /^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|169\.254\.|f[cd][0-9a-f]{2}:|fe80:)/i;

const when = (iso: string) => new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const day = (iso: string) => new Date(iso).toLocaleDateString(undefined, { dateStyle: 'medium' });
const ms = (v: number | null) => (v === null ? '' : v < 10 ? v.toFixed(1) : Math.round(v).toString());
const plural = (n: number, one: string, many: string) => `${n.toLocaleString()} ${n === 1 ? one : many}`;

/** Who a hop belongs to, in as few words as possible: the provider ("NAME - Name, Inc." by its second half), or else the hop itself. */
const owner = (h: RouteHop) => h.as_name?.replace(/^\S+ - (?=\S)/, '') ?? h.device?.name ?? h.name ?? h.ip;
/** The hop itself. */
const hopName = (h: RouteHop) => h.device?.name ?? h.name ?? h.ip ?? 'no answer';

/**
 * A route as its owners in order, each once in a row. Silent hops say nothing. Where providers are
 * known, a hop nobody is known for counts with the one before it, or as the private network up front.
 */
function owners(hops: RouteHop[]): { label: string; hops: number[] }[] {
    const providers = hops.some((h) => h.as_name !== null);
    const out: { label: string; hops: number[] }[] = [];
    hops.forEach((h, i) => {
        const last = out[out.length - 1];
        const unknown = providers && h.ip !== null && h.as_name === null && h.device === null;
        if (unknown && last) {
            last.hops.push(i);
            return;
        }
        const label = unknown && PRIVATE.test(h.ip!) ? 'Private network' : owner(h);
        if (label === null) return;
        if (last?.label === label) last.hops.push(i);
        else out.push({ label, hops: [i] });
    });
    return out;
}

const routeLabel = (hops: RouteHop[]) => owners(hops).map((o) => o.label).join(', ') || 'No hop answered';

function Tag({ children, tone = 'plain' }: { children: ReactNode; tone?: 'plain' | 'warn' | 'ok' }) {
    const cls = { plain: 'bg-white/[0.06] text-white/70', warn: 'bg-amber-400/15 text-amber-300', ok: 'bg-emerald-400/15 text-emerald-300' }[tone];
    return <span className={`inline-block whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium ${cls}`}>{children}</span>;
}

type Tone = 'ok' | 'warn' | 'down' | 'off';
const TONE: Record<Tone, [string, string]> = {
    ok: ['bg-emerald-400/10', 'bg-emerald-400'],
    warn: ['bg-amber-400/10', 'bg-amber-400'],
    down: ['bg-rose-400/10', 'bg-rose-400'],
    off: ['bg-white/[0.04]', 'bg-zinc-500'],
};

function Banner({ tone, title, text, right }: { tone: Tone; title: string; text: ReactNode; right?: ReactNode }) {
    return (
        <div role="status" className={`flex flex-wrap items-center gap-3 rounded-2xl px-4 py-3 text-sm ${TONE[tone][0]}`}>
            <span className={`h-2 w-2 shrink-0 rounded-full ${TONE[tone][1]}`} />
            <div className="min-w-0 flex-1 [overflow-wrap:anywhere]">
                <p className="font-semibold text-white">{title}</p>
                <p className="text-[13px] leading-5 text-white/70">{text}</p>
            </div>
            {right}
        </div>
    );
}

/** The change in words: what the first differing hop was, and is. */
function changeText(c: TraceComparison, row: number): string {
    const r = c.rows[row];
    const before = r.before !== null ? c.before?.hops[r.before] : undefined;
    const after = r.after !== null ? c.now.hops[r.after] : undefined;
    if (before && after) {
        const other = owner(before) !== owner(after);
        return `Through ${other ? owner(after) : hopName(after)} instead of ${other ? owner(before) : hopName(before)}`;
    }
    return after ? `With an extra hop, ${hopName(after)}` : `Without ${before ? hopName(before) : 'one of the hops'}`;
}

function summaryBanner(d: DeviceTraceroutes): { tone: Tone; title: string; text: string } {
    const { summary: s, comparison: c } = d;
    if (!s || !c) {
        if (d.by_agent) return { tone: 'off', title: 'Not traced', text: 'This device is polled by an agent, and agents can’t run traceroutes yet.' };
        if (d.address === null) return { tone: 'off', title: 'Not traced', text: 'This device has no management IP.' };
        if (d.failed) return { tone: 'down', title: 'The trace didn’t work', text: 'No hop answered, not even the first one.' };
        if (!d.enabled) return { tone: 'off', title: 'Traceroutes are off', text: 'An admin can turn them on under Settings, Engine.' };
        if (!d.automatic) {
            return {
                tone: 'off',
                title: 'Not traced',
                text: d.paused ? 'This device is paused.' : 'Automatic traces cover routers, and Internet / Upstream devices with a public address.',
            };
        }
        return { tone: 'off', title: 'No traces yet', text: d.next_run_at ? `The first one is due by ${when(d.next_run_at)}.` : 'The first one is on its way.' };
    }

    const delta = s.delta_ms ?? 0;
    const row = s.changed_row;
    if (s.state === 'unreached') {
        const answered = c.now.hops.filter((h) => h.ip !== null);
        const last = answered[answered.length - 1];
        return {
            tone: s.problem && s.down ? 'down' : 'warn',
            title: s.last_answer ? `The trace stops after hop ${s.last_answer}` : 'The trace got no answer',
            text: `${last ? `The last answer came from ${owner(last)}. ` : ''}The device itself didn’t answer.${s.down ? '' : ' Some devices never answer a trace, even while they answer pings.'}`,
        };
    }
    if (s.state === 'changed' && row !== null) {
        const r = c.rows[row];
        const hop = (r.after ?? r.before ?? 0) + 1;
        const speed = Math.abs(delta) < 1 ? '' : `, and ${Math.round(Math.abs(delta))} ms ${delta > 0 ? 'slower' : 'faster'}`;
        const others = s.others_changed > 0 ? ` Other devices that changed route at the same time: ${s.others_changed}.` : '';
        return { tone: s.problem ? 'warn' : 'ok', title: `The route changed at hop ${hop}`, text: `${changeText(c, row)} since ${when(s.changed_at ?? s.at)}${speed}.${others}` };
    }
    if (s.state === 'slower' && c.slower_from_row !== null) {
        const after = c.rows[c.slower_from_row].after ?? 0;
        return {
            tone: 'warn',
            title: `Same route, slower from hop ${after + 1} on`,
            text: `${Math.round(delta)} ms more than usual, starting at ${owner(c.now.hops[after]) ?? 'a hop that didn’t answer'}. The way back may have changed: a trace only shows the way out.`,
        };
    }
    const figures = `${plural(s.traces, 'trace', 'traces')}, ${ms(s.min_ms)} to ${ms(s.max_ms)} ms, ${ms(s.avg_ms)} on average.`;
    if (s.state === 'alternating') {
        return { tone: 'ok', title: `${s.routes_recent} routes in turn`, text: 'Normal for a connection that shares its load. Going from one to the other doesn’t count as a change.' };
    }
    return { tone: 'ok', title: s.since ? `The route hasn’t changed since ${day(s.since)}` : 'The route hasn’t changed', text: `${figures} Last one ${when(s.at)}.` };
}

function Chain({ label, side, hot }: { label: string; side: TraceSide; hot?: Set<number> }) {
    return (
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
            <span className="w-24 shrink-0 text-xs text-white/50">{label}</span>
            <div className="flex min-w-0 flex-1 basis-72 flex-wrap items-center gap-1.5">
                {owners(side.hops).map((o, i) => (
                    <Fragment key={i}>
                        {i > 0 && <ArrowRight aria-hidden className="h-3 w-3 shrink-0 text-white/35" />}
                        <span className={`rounded-lg px-2.5 py-1 text-[13px] leading-[18px] [overflow-wrap:anywhere] ${o.hops.some((h) => hot?.has(h)) ? 'bg-amber-400/10 text-amber-300' : 'bg-white/[0.05] text-white'}`}>{o.label}</span>
                    </Fragment>
                ))}
            </div>
            <span className="text-[13px] tabular-nums text-white">{side.reached ? `${ms(side.avg_ms)} ms` : 'Didn’t arrive'}</span>
        </div>
    );
}

function HopCell({ side, index }: { side: TraceSide; index: number | null }) {
    if (index === null) return null;
    const h = side.hops[index];
    const name = h.device?.name ?? h.name;
    const who = h.as_name ? `${h.as_name}, AS${h.asn}` : null;
    return (
        <div className="flex gap-2.5">
            <span className="w-4 shrink-0 text-right text-white/50">{index + 1}</span>
            {h.ip === null ? (
                <span className="text-white/50">No answer</span>
            ) : (
                <div className="min-w-0 [overflow-wrap:anywhere]">
                    {h.device ? (
                        <button type="button" onClick={() => openDevicePage(h.device!.id)} className="text-left text-emerald-300 hover:underline">{h.device.name}</button>
                    ) : (
                        <span className="text-white">{name ?? h.ip}</span>
                    )}
                    {(name || who) && (
                        <p className="text-xs leading-[17px] text-white/50">
                            {name && <span className="font-mono">{h.ip}</span>}
                            {name && who && ' · '}
                            {who}
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}

const th = 'whitespace-nowrap border-b border-white/[0.08] px-3 py-2 text-left text-xs font-medium text-white/50';
const td = 'border-b border-white/[0.05] px-3 py-2 align-top text-[13px] leading-[18px] text-white tabular-nums';
const right = 'text-right';

function CompareTable({ c }: { c: TraceComparison }) {
    return (
        <div className="overflow-x-auto">
            <table className={`w-full ${c.before ? 'min-w-[760px]' : 'min-w-[420px]'}`}>
                <thead>
                    <tr>
                        {c.before && <th className={th}>Last healthy, {when(c.before.at)}</th>}
                        {c.before && <th className={`${th} ${right}`}>Average</th>}
                        <th className={th}>{c.before ? 'This trace' : 'Hop'}, {when(c.now.at)}</th>
                        <th className={`${th} ${right}`}>Average</th>
                        {c.before && <th className={th}><span className="sr-only">What changed</span></th>}
                    </tr>
                </thead>
                <tbody>
                    {c.rows.map((r, i) => {
                        const slow = c.slower_from_row !== null && i >= c.slower_from_row;
                        return (
                            <tr key={i} className={r.state === 'same' ? '' : 'bg-amber-400/[0.05]'}>
                                {c.before && <td className={`${td} w-[38%]`}><HopCell side={c.before} index={r.before} /></td>}
                                {c.before && <td className={`${td} ${right}`}>{r.before !== null && ms(c.before.hops[r.before].avg_ms)}</td>}
                                <td className={`${td} ${c.before ? 'w-[38%]' : ''}`}><HopCell side={c.now} index={r.after} /></td>
                                <td className={`${td} ${right} ${slow ? 'text-amber-300!' : ''}`}>{r.after !== null && ms(c.now.hops[r.after].avg_ms)}</td>
                                {c.before && (
                                    <td className={`${td} ${right}`}>{r.state !== 'same' && <Tag tone="warn">{{ changed: 'Changed', new: 'New', gone: 'Gone' }[r.state]}</Tag>}</td>
                                )}
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

function Section({ title, text, right: action, children }: { title: string; text: string; right?: ReactNode; children: ReactNode }) {
    return (
        <section className="min-w-0 space-y-4 rounded-2xl bg-white/[0.02] p-4 ring-1 ring-white/[0.06]">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0 flex-1 basis-64">
                    <h2 className="text-sm font-bold text-white">{title}</h2>
                    <p className="mt-0.5 text-xs leading-relaxed text-white/50">{text}</p>
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}

function Comparison({ c, device }: { c: TraceComparison; device: Device }) {
    const hot = new Set(c.rows.filter((r) => r.state !== 'same' && r.after !== null).map((r) => r.after as number));
    const hops = [...c.now.hops, ...(c.before?.hops ?? [])];
    // Private addresses all the way: the trace went through a tunnel.
    const tunnel = device.device_type === 'router' && hops.some((h) => h.ip !== null) && hops.every((h) => h.ip === null || PRIVATE.test(h.ip));
    return (
        <>
            <div className="space-y-2">
                {c.before && <Chain label="Last healthy" side={c.before} />}
                <Chain label={c.before ? 'This trace' : 'Route'} side={c.now} hot={c.before ? hot : undefined} />
            </div>
            <CompareTable c={c} />
            {tunnel && <p className="text-xs leading-relaxed text-white/50">This router is reached over private addresses only. If that’s a VPN, the providers in between don’t show. Devices in My Mate are named and linked.</p>}
        </>
    );
}

/**
 * The routes to this device over time: the latest trace beside the last healthy one, every route
 * it has used, and the traces kept in full. ?run= shows one of those instead of the latest.
 */
export function TraceroutesTab({ device, params }: { device: Device; params: URLSearchParams }) {
    const { data: d, isError } = useDeviceTraceroutes(device.id);
    const { data: me } = useCurrentUser();
    const trace = useTraceNow(device.id);
    const runId = Number(params.get('run')) || null;
    const run = useTraceRun(device.id, runId);
    const card = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (runId !== null) card.current?.scrollIntoView({ block: 'nearest' });
    }, [runId]);

    if (!d) return <p className={`text-sm ${isError ? 'text-rose-300' : 'text-white/35'}`}>{isError ? 'Couldn’t load the traceroutes.' : 'Loading...'}</p>;

    const b = summaryBanner(d);
    const shown = runId !== null ? run.data : d.comparison;
    const canTrace = !d.by_agent && d.address !== null;
    const alert = d.summary?.problem && (d.runs[0]?.alert_ids.length ?? 0) > 0;
    const kept = d.healthy_days ? `in the last ${d.healthy_days} days` : 'so far';

    const traceNow = (
        <button
            type="button"
            className={actionBtn}
            disabled={d.running || trace.isPending}
            onClick={() => {
                setQuery({ run: null });
                trace.mutate(undefined, { onError: () => pushToast({ title: 'Couldn’t start a trace', tone: 'down' }) });
            }}
        >
            {d.running ? 'Tracing...' : 'Trace now'}
        </button>
    );

    return (
        <div className="space-y-4">
            <Banner
                {...b}
                right={
                    <div className="flex flex-wrap gap-2">
                        {alert && <button type="button" className={actionBtn} onClick={() => setView('alerts')}>View the alert</button>}
                        {canTrace && !d.comparison && traceNow}
                    </div>
                }
            />
            {d.failed && d.comparison && <Banner tone="down" title="The last trace didn’t work" text="No hop answered, not even the first one. What’s below is from before it." />}
            {!d.as_lookups && d.comparison && (
                <p className="text-xs text-white/50">
                    {me?.is_admin ? (
                        <>
                            Turn on AS/ASN lookups under <button type="button" onClick={() => setView('settings')} className="text-emerald-300 hover:underline">Settings</button>, Engine, to see which provider each hop belongs to.
                        </>
                    ) : (
                        'AS/ASN lookups are off, so providers aren’t named.'
                    )}
                </p>
            )}

            {(d.comparison || runId !== null) && (
                <div ref={card}>
                    <Section
                        title={runId !== null ? 'One trace and the healthy one before it' : d.comparison?.before ? 'Route now and before' : 'Route now'}
                        text={`${shown?.before ? 'Compared with the last trace taken while this connection was healthy. ' : ''}Times are in milliseconds.`}
                        right={
                            runId !== null ? (
                                <button type="button" className={actionBtn} onClick={() => setQuery({ run: null })}>Back to the latest</button>
                            ) : canTrace ? traceNow : undefined
                        }
                    >
                        {shown ? <Comparison c={shown} device={device} /> : <Empty>{run.isError ? 'This trace isn’t stored any more.' : 'Loading...'}</Empty>}
                    </Section>
                </div>
            )}

            {d.routes.length > 0 && (
                <Section
                    title="Routes seen"
                    text={`Every route this connection has used ${kept}. A route that stays the same is stored once, and each new trace updates its figures. Traces during a problem don’t count, unless the route was only used then.`}
                >
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[760px]">
                            <thead>
                                <tr>
                                    <th className={th}>Route</th>
                                    <th className={th}>In use</th>
                                    {['Traces', 'Min', 'Average', 'Max', 'Loss'].map((x) => <th key={x} className={`${th} ${right}`}>{x}</th>)}
                                </tr>
                            </thead>
                            <tbody>
                                {d.routes.map((r) => (
                                    <tr key={r.id}>
                                        <td className={`${td} w-2/5 [overflow-wrap:anywhere]`}>
                                            {routeLabel(r.hops)}
                                            <p className="text-xs leading-[17px] text-white/50">{plural(r.hops.length, 'hop', 'hops')}</p>
                                            {(r.in_use || !r.healthy) && (
                                                <div className="mt-1 flex flex-wrap gap-1">
                                                    {r.in_use && <Tag tone="ok">In use now</Tag>}
                                                    {!r.healthy && <Tag tone="warn">Only during a problem</Tag>}
                                                </div>
                                            )}
                                        </td>
                                        <td className={td}>{day(r.first_seen_at) === day(r.last_seen_at) ? day(r.first_seen_at) : `${day(r.first_seen_at)} to ${day(r.last_seen_at)}`}</td>
                                        <td className={`${td} ${right}`}>{r.traces.toLocaleString()}</td>
                                        <td className={`${td} ${right}`}>{ms(r.min_ms)}</td>
                                        <td className={`${td} ${right}`}>{ms(r.avg_ms)}</td>
                                        <td className={`${td} ${right}`}>{ms(r.max_ms)}</td>
                                        <td className={`${td} ${right}`}>{r.loss_pct}%</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Section>
            )}

            {d.runs.length > 0 && (
                <Section title="Traces kept in full" text="Traces around an alert or started by hand, and the first one on each new route.">
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[640px]">
                            <thead>
                                <tr>
                                    <th className={th}>When</th>
                                    <th className={th}>Why</th>
                                    <th className={th}>Route</th>
                                    <th className={`${th} ${right}`}>Average</th>
                                    <th className={th}><span className="sr-only">Compare</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                {d.runs.map((r) => (
                                    <tr key={r.id} className={r.id === runId ? 'bg-white/[0.04]' : ''}>
                                        <td className={`${td} whitespace-nowrap`}>{when(r.at)}</td>
                                        <td className={`${td} whitespace-nowrap`}>{REASON[r.reason]}</td>
                                        <td className={`${td} w-2/5 [overflow-wrap:anywhere]`}>{routeLabel(r.hops)}</td>
                                        <td className={`${td} ${right}`}>{r.reached ? ms(r.avg_ms) : 'Didn’t arrive'}</td>
                                        <td className={`${td} ${right}`}>
                                            <button type="button" onClick={() => setQuery({ run: String(r.id) }, { push: true })} className="text-emerald-300 hover:underline">
                                                {r.id === runId ? 'Shown' : 'Compare'}
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Section>
            )}
        </div>
    );
}
