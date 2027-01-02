import { useEffect, useRef, useState, type ReactNode } from 'react';
import { ListMagnifyingGlass } from '@phosphor-icons/react';
import { ConfirmDialog } from '../../../components/Dialog';
import { Toggle } from '../../../components/Toggle';
import { validationMessage } from '../../../lib/apiClient';
import { pushToast } from '../../../lib/toast';
import { useAsLookup, useRemoveAsList, useSaveAsLookup, useTestAsLookup, useUpdateAsList, type AsLookupInput, type AsLookupView } from '../api/asLookup';

const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';
const field =
    'w-full rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none [color-scheme:dark] ' +
    'transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';
const label = 'mb-1 block text-[10px] font-semibold uppercase tracking-wider text-white/45';
const secondary =
    'rounded-full bg-white/[0.04] px-3 py-2 text-xs font-medium text-white/70 ring-1 ring-white/10 transition hover:text-white disabled:opacity-40 disabled:hover:text-white/70';

const WARN = [
    [1, '1 month'],
    [3, '3 months'],
    [6, '6 months'],
    [9, '9 months'],
    [12, '1 year'],
    [0, 'Never'],
] as const;

type Tone = 'ok' | 'warn' | 'down' | 'off';
const TONE: Record<Tone, { box: string; dot: string }> = {
    ok: { box: 'bg-emerald-400/10', dot: 'bg-emerald-400' },
    warn: { box: 'bg-amber-400/10', dot: 'bg-amber-400' },
    down: { box: 'bg-rose-400/10', dot: 'bg-rose-400' },
    off: { box: 'bg-white/[0.04]', dot: 'bg-zinc-500' },
};

const day = (iso: string) => new Date(iso).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
const time = (iso: string) => new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const ranges = (l: NonNullable<AsLookupView['list']>) => (l.ranges_v4 + l.ranges_v6).toLocaleString();
const size = (bytes: number) => (bytes < 1024 * 1024 ? 'Under 1 MB' : `${Math.round(bytes / 1024 / 1024)} MB`);

function age(iso: string): string {
    const days = Math.floor((Date.now() - new Date(iso).getTime()) / 86_400_000);
    return days < 1 ? 'today' : days === 1 ? '1 day old' : `${days} days old`;
}

/** What the card says at the top, from the saved settings (not the ones being edited). */
function status(v: AsLookupView): { tone: Tone; title: string; text: string } {
    if (v.updating) {
        return { tone: 'ok', title: 'Updating the list', text: v.list ? 'The current list stays in use until the new one is ready.' : 'Providers show as unknown until it’s in.' };
    }
    if (!v.enabled) {
        return v.list
            ? { tone: 'off', title: 'Off. A local list is still stored', text: `It was published ${day(v.list.published_at)} and takes up ${size(v.list.bytes)}. It isn’t being used.` }
            : { tone: 'off', title: 'Off', text: 'My Mate doesn’t look up who owns an address. Nothing is downloaded or sent.' };
    }
    if (v.type === 'remote') {
        const r = v.remote;
        if (r.failed_at) return { tone: 'down', title: `${r.service} isn’t answering`, text: `No answer since ${time(r.failed_at)}. New addresses show as unknown, and My Mate keeps trying.` };
        return { tone: 'ok', title: 'Remote lookups are on', text: r.answered_at ? `${r.service} last answered ${time(r.answered_at)}.` : 'Nothing has been looked up yet.' };
    }
    if (v.error) {
        const next = v.next_update_at ? ` Next try ${time(v.next_update_at)}.` : '';
        const kept = v.list ? ` Still using the list published ${day(v.list.published_at)}.` : '';
        return { tone: 'down', title: v.error.rejected ? 'New list not used' : 'Last update failed', text: `${v.error.at ? `${time(v.error.at)}: ` : ''}${v.error.message}${kept}${next}` };
    }
    if (!v.list) {
        return { tone: 'off', title: 'No list yet', text: v.auto_update ? 'It downloads by itself within the hour, about 11 MB.' : 'Press Update now to download it, or upload a file.' };
    }
    if (v.list.old) {
        const limit = WARN.find(([m]) => m === v.warn_months)?.[1];
        return { tone: 'warn', title: `The list is over ${limit} old`, text: `It was published ${day(v.list.published_at)}. Some providers may be out of date.` };
    }
    return {
        tone: 'ok',
        title: 'Local list is ready',
        text: `${ranges(v.list)} ranges, published ${day(v.list.published_at)}.${v.next_update_at ? ` Next update ${day(v.next_update_at)}.` : ' Automatic downloads are off.'}`,
    };
}

function Figure({ name, value, sub }: { name: string; value: ReactNode; sub?: string }) {
    return (
        <div className="flex justify-between gap-4 text-[13px] leading-5">
            <dt className="shrink-0 text-white/55">{name}</dt>
            <dd className="min-w-0 text-right tabular-nums text-white [overflow-wrap:anywhere]">
                {value}
                {sub && <span className="block text-xs leading-4 text-white/50">{sub}</span>}
            </dd>
        </div>
    );
}

function Figures({ v }: { v: AsLookupView }) {
    const { list: l, remote: r } = v;
    if (v.type === 'local' && !l) return null;
    return (
        <div className="border-t border-white/[0.08] pt-3.5">
            <h3 className={label}>Figures</h3>
            <dl className="mt-2 space-y-2">
                {v.type === 'remote' ? (
                    <>
                        <Figure name="Service" value={r.service} />
                        <Figure name="Answers stored" value={r.answers.toLocaleString()} sub={`each kept for ${r.answer_days} days`} />
                        <Figure name="Last answer" value={r.answered_at ? time(r.answered_at) : 'None yet'} />
                        <Figure name="Space used" value={size(r.bytes)} />
                    </>
                ) : (
                    l && (
                        <>
                            <Figure name="Address ranges" value={ranges(l)} sub={`${l.ranges_v4.toLocaleString()} IPv4 and ${l.ranges_v6.toLocaleString()} IPv6`} />
                            <Figure name="Providers" value={l.names.toLocaleString()} />
                            <Figure name="List published" value={day(l.published_at)} sub={age(l.published_at)} />
                            <Figure name="Last updated here" value={time(l.loaded_at)} />
                            {l.checked_at !== l.loaded_at && <Figure name="Last checked for a newer one" value={time(l.checked_at)} />}
                            <Figure name="Next update" value={v.next_update_at ? time(v.next_update_at) : 'By hand only'} />
                            <Figure name="Space used" value={size(l.bytes)} />
                            <Figure
                                name="Source"
                                value={l.source === 'upload' ? 'Uploaded file' : l.source === v.default_source_url ? 'IPtoASN' : l.source}
                                sub={l.source === v.default_source_url ? 'Public domain' : undefined}
                            />
                        </>
                    )
                )}
            </dl>
        </div>
    );
}

/**
 * AS/ASN lookups: who announces a public address, from a list on this server or from bgp.tools.
 * The status and figures follow what's saved; the controls show the choice being made.
 */
export function AsLookupSection() {
    const { data: v, isError } = useAsLookup();
    const save = useSaveAsLookup();
    const update = useUpdateAsList();
    const remove = useRemoveAsList();
    const test = useTestAsLookup();
    const [draft, setDraft] = useState<Partial<AsLookupInput>>({});
    const [confirmRemove, setConfirmRemove] = useState(false);
    const file = useRef<HTMLInputElement>(null);

    // Say how an update that was being followed ended.
    const wasUpdating = useRef(false);
    useEffect(() => {
        if (!v) return;
        if (wasUpdating.current && !v.updating) {
            pushToast(v.error ? { title: 'AS list not updated', detail: v.error.message, tone: 'down' } : { title: 'AS list is up to date', tone: 'up' });
        }
        wasUpdating.current = v.updating;
    }, [v]);

    if (!v) {
        return (
            <section className={card}>
                <h2 className="text-sm font-bold text-white">AS/ASN lookups</h2>
                <p className={`mt-1 text-xs ${isError ? 'text-rose-300' : 'text-white/40'}`}>{isError ? 'Couldn’t load these settings.' : 'Loading...'}</p>
            </section>
        );
    }

    const form: AsLookupInput = {
        enabled: v.enabled,
        type: v.type,
        auto_update: v.auto_update,
        interval: v.interval,
        warn_months: v.warn_months,
        source_url: v.source_url,
        ...draft,
    };
    const dirty = (Object.keys(draft) as (keyof AsLookupInput)[]).some((k) => draft[k] !== v[k]);
    const set = <K extends keyof AsLookupInput>(k: K, value: AsLookupInput[K]) => setDraft((d) => ({ ...d, [k]: value }));
    const local = form.enabled && form.type === 'local';
    const s = status(v);
    const canRemove = v.list !== null && !v.updating && !(v.enabled && v.type === 'local' && v.auto_update);
    const listBusy = v.updating || update.isPending;
    const saveFirst = dirty ? 'Save your changes first' : undefined;

    const failed = (title: string) => (e: unknown) => {
        const message = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
        pushToast({ title, detail: validationMessage(e) ?? message, tone: 'down' });
    };

    return (
        <section className={`${card} space-y-4`}>
            <div>
                <div className="flex items-center gap-2">
                    <ListMagnifyingGlass weight="light" className="h-4 w-4 text-white/50" />
                    <h2 className="text-sm font-bold text-white">AS/ASN lookups</h2>
                </div>
                <p className="mt-1 text-xs leading-relaxed text-white/45">
                    Settings affecting the lookups of Autonomous System (AS) and Autonomous System Number (ASN) information for IP address ownership lookups.
                </p>
            </div>

            <div role="status" className={`flex items-start gap-2.5 rounded-xl px-3 py-2.5 text-[13px] leading-5 ${TONE[s.tone].box}`}>
                <span className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${TONE[s.tone].dot} ${v.updating ? 'animate-pulse motion-reduce:animate-none' : ''}`} />
                <div className="min-w-0 [overflow-wrap:anywhere]">
                    <p className="font-semibold text-white">{s.title}</p>
                    <p className="text-white/70">{s.text}</p>
                </div>
            </div>

            <div className="flex items-center justify-between gap-4">
                <span className="text-sm text-white/75">AS lookups</span>
                <Toggle checked={form.enabled} onChange={(x) => set('enabled', x)} label="AS lookups" />
            </div>

            {form.enabled && (
                <div role="group" aria-labelledby="as-lookup-type">
                    <span id="as-lookup-type" className={label}>Lookup type</span>
                    <div className="flex gap-2">
                        {(['local', 'remote'] as const).map((t) => (
                            <button
                                key={t}
                                type="button"
                                aria-pressed={form.type === t}
                                onClick={() => set('type', t)}
                                className={`rounded-full px-3 py-1 text-xs ring-1 transition ${
                                    form.type === t ? 'bg-emerald-500/15 text-emerald-200 ring-emerald-400/30' : 'text-white/65 ring-white/10 hover:text-white'
                                }`}
                            >
                                {t === 'local' ? 'Local' : 'Remote'}
                            </button>
                        ))}
                    </div>
                    <p className="mt-2 text-xs leading-relaxed text-white/50">
                        {form.type === 'local'
                            ? 'Looks addresses up in a list kept on this server. Nothing is sent out.'
                            : `Asks ${v.remote.service}. This sends it the public addresses My Mate looks up, your sites’ included.`}
                    </p>
                </div>
            )}

            {local && (
                <>
                    <div className="flex items-center justify-between gap-4">
                        <span className="text-sm text-white/75">Download the list automatically</span>
                        <Toggle checked={form.auto_update} onChange={(x) => set('auto_update', x)} label="Download the list automatically" />
                    </div>
                    <div className="grid grid-cols-2 gap-4">
                        <label>
                            <span className={label}>How often</span>
                            <select
                                className={`${field} disabled:opacity-50`}
                                disabled={!form.auto_update}
                                value={form.interval}
                                onChange={(e) => set('interval', e.target.value as AsLookupInput['interval'])}
                            >
                                <option value="week">Every week</option>
                                <option value="month">Every month</option>
                            </select>
                        </label>
                        <label>
                            <span className={label}>Warn when older than</span>
                            <select className={field} value={form.warn_months} onChange={(e) => set('warn_months', Number(e.target.value))}>
                                {WARN.map(([m, text]) => (
                                    <option key={m} value={m}>{text}</option>
                                ))}
                            </select>
                        </label>
                    </div>
                    <div>
                        <label>
                            <span className={label}>Download address</span>
                            <input className={`${field} font-mono text-xs!`} value={form.source_url} onChange={(e) => set('source_url', e.target.value)} spellCheck={false} />
                        </label>
                        <p className="mt-1.5 text-xs leading-relaxed text-white/50">
                            Change it to use your own copy. No internet access here? Upload the file instead.
                            {form.source_url !== v.default_source_url && (
                                <>
                                    {' '}
                                    <button type="button" onClick={() => set('source_url', v.default_source_url)} className="text-emerald-300 hover:underline">
                                        Use the default
                                    </button>
                                </>
                            )}
                        </p>
                    </div>
                </>
            )}

            <div className="flex flex-wrap items-center justify-end gap-2">
                {canRemove && (
                    <button type="button" className={secondary} onClick={() => setConfirmRemove(true)}>
                        Remove list
                    </button>
                )}
                {v.enabled && v.type === 'remote' && form.enabled && form.type === 'remote' && (
                    <button
                        type="button"
                        className={secondary}
                        disabled={test.isPending}
                        onClick={() =>
                            test.mutate(undefined, {
                                onSuccess: (d) => pushToast(d.remote.failed_at ? { title: `${d.remote.service} didn’t answer`, tone: 'down' } : { title: `${d.remote.service} answered`, tone: 'up' }),
                                onError: failed('Couldn’t check the service'),
                            })
                        }
                    >
                        {test.isPending ? 'Checking...' : v.remote.failed_at ? 'Try again' : 'Check the service'}
                    </button>
                )}
                {local && (
                    <>
                        <input
                            ref={file}
                            type="file"
                            accept=".gz,.tsv,.txt"
                            className="hidden"
                            aria-label="AS list file"
                            onChange={(e) => {
                                const f = e.target.files?.[0];
                                e.target.value = '';
                                if (f) update.mutate(f, { onError: failed('Couldn’t upload the list') });
                            }}
                        />
                        <button type="button" className={secondary} disabled={listBusy || dirty} title={saveFirst} onClick={() => file.current?.click()}>
                            Upload a file
                        </button>
                        <button type="button" className={secondary} disabled={listBusy || dirty} title={saveFirst} onClick={() => update.mutate(null, { onError: failed('Couldn’t start the update') })}>
                            {listBusy ? 'Updating...' : v.error ? 'Try again' : 'Update now'}
                        </button>
                    </>
                )}
                <button
                    type="button"
                    disabled={!dirty || save.isPending}
                    onClick={() =>
                        save.mutate(form, {
                            onSuccess: () => {
                                setDraft({});
                                pushToast({ title: 'AS/ASN lookups saved', tone: 'info' });
                            },
                            onError: failed('Couldn’t save AS/ASN lookups'),
                        })
                    }
                    className="rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {save.isPending ? 'Saving...' : 'Save'}
                </button>
            </div>

            {v.enabled && form.enabled && form.type === v.type && <Figures v={v} />}

            {confirmRemove && v.list && (
                <ConfirmDialog
                    title="Remove the local list"
                    message={`This frees ${size(v.list.bytes)}. Local lookups need the list downloaded or uploaded again.`}
                    confirmLabel="Remove list"
                    tone="danger"
                    busy={remove.isPending}
                    onConfirm={() =>
                        remove.mutate(undefined, {
                            onSuccess: () => pushToast({ title: 'AS list removed', tone: 'info' }),
                            onError: failed('Couldn’t remove the list'),
                            onSettled: () => setConfirmRemove(false),
                        })
                    }
                    onClose={() => setConfirmRemove(false)}
                />
            )}
        </section>
    );
}
