import { X } from '@phosphor-icons/react';
import { card, quietBtn } from '../../sites/lib/ui';
import { openDevicePage } from '../../device-page/lib/location';
import { relativeTime } from '../../../lib/relativeTime';
import type { CheckedDevice } from '../api/topologies';
import { extraLinks, fixes, foundText, portText, recordedText } from '../lib/tree';
import { ResultPill } from './ResultPill';
import { ViewOnMap } from './ViewOnMap';

/** One device: what's recorded, what was found, and the evidence for it. */
export function EvidencePanel({ device: d, onClose }: { device: CheckedDevice; onClose: () => void }) {
    const todo = fixes(d);
    const extra = extraLinks(d).length;
    const up = d.found?.device.name;
    return (
        <aside aria-label={`Why: ${d.name}`} className={`${card} sticky top-0 flex w-full flex-col gap-4 lg:max-h-full lg:w-[340px] lg:shrink-0 lg:overflow-y-auto`}>
            <div className="flex items-start justify-between gap-2">
                <div className="flex flex-wrap items-center gap-2">
                    <h2 className="text-sm font-bold text-white">{d.name}</h2>
                    <ResultPill device={d} />
                </div>
                <button type="button" onClick={onClose} aria-label="Close" className="rounded-lg p-1 text-white/55 hover:text-white">
                    <X className="h-4 w-4" />
                </button>
            </div>
            <dl className="grid grid-cols-[72px_1fr] gap-x-3 gap-y-1 text-sm">
                <dt className="text-white/55">Recorded</dt>
                <dd className="break-words text-white/85">{recordedText(d)}</dd>
                <dt className="text-white/55">Found</dt>
                <dd className="break-words text-white/85">{foundText(d)}</dd>
            </dl>
            {d.reason && <p className="text-sm text-white/80">{d.reason}</p>}
            {extra > 0 && (
                <section className="flex flex-col items-start gap-1.5 rounded-xl bg-amber-500/[0.07] px-3.5 py-3 text-sm text-white/80 ring-1 ring-amber-400/25">
                    <h3 className="font-semibold text-amber-300">{extra === 1 ? 'Extra link' : `${extra} extra links`} with no port</h3>
                    <p>
                        {extra === 1 ? `There's a second link to ${up} that doesn't say which port. ` : `There are ${extra} more links to ${up} that don't say which port. `}
                        The link on {portText(d.recorded.links[0].far_port ?? '')} matches the network, so {extra === 1 ? 'this one is' : 'these are'} probably left over.
                    </p>
                    {d.maps.length > 0 && <p>To remove {extra === 1 ? 'it' : 'them'}, open the device on a map and delete {extra === 1 ? 'the link' : 'the links'} in its panel.</p>}
                    <ViewOnMap device={d} />
                </section>
            )}
            <section className="flex flex-col gap-3">
                <h3 className="text-xs font-semibold uppercase tracking-wider text-white/55">Evidence</h3>
                {d.evidence.length === 0 && <p className="text-sm text-white/60">Nothing on the network shows where it is.</p>}
                <ul className="flex flex-col gap-3">
                    {d.evidence.map((e, i) => (
                        <li key={i} className="flex flex-col gap-0.5 text-sm">
                            <span className="break-words font-semibold text-white">{e.title}</span>
                            {e.detail && <span className="text-white/75">{e.detail}</span>}
                            {e.at && <span className="text-xs text-white/55">Read {relativeTime(e.at)}</span>}
                        </li>
                    ))}
                </ul>
                {d.found && d.found.reads > 1 && <p className="text-xs text-white/55">The last {d.found.reads} reads agree.</p>}
            </section>
            {todo.length > 0 && (
                <section className="flex flex-col gap-1.5">
                    <h3 className="text-xs font-semibold uppercase tracking-wider text-white/55">What would put it right</h3>
                    <ul className="list-disc space-y-1 pl-4 text-sm text-white/85">
                        {todo.map((t) => <li key={t}>{t}</li>)}
                    </ul>
                </section>
            )}
            <button type="button" onClick={() => openDevicePage(d.id)} className={`${quietBtn} self-start`}>Open device</button>
        </aside>
    );
}
