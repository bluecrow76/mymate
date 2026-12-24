import { useState } from 'react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { td, th } from '../../sites/lib/ui';
import { SortTh, type Sort } from '../../sites/components/SortTh';
import type { CheckedDevice } from '../api/topologies';
import { extraLinks, extraText, foundText, recordedText, resultLabel } from '../lib/tree';
import { RowMenuCell, rowMenu, type DeviceMenuHandle } from './DeviceMenu';
import { ResultPill } from './ResultPill';
import { Segments } from './Segments';
import { ViewOnMap } from './ViewOnMap';

type Col = 'name' | 'result';
type Show = 'fix' | 'unverified';

/** The same findings as a flat list: what can be put right, and what can't be checked. */
export function ProblemsTable({ devices, selected, onSelect, menu }: { devices: CheckedDevice[]; selected: number | null; onSelect: (id: number) => void; menu: DeviceMenuHandle }) {
    const [show, setShow] = useState<Show>('fix');
    const [sort, setSort] = useState<Sort<Col>>({ col: 'result', dir: 'asc' });
    const fix = devices.filter((d) => d.result === 'wrong' || d.result === 'incomplete');
    const unverified = devices.filter((d) => d.result === 'unverified');

    const name = (a: CheckedDevice, b: CheckedDevice) => a.name.localeCompare(b.name, undefined, { numeric: true });
    const extra = devices.filter((d) => extraLinks(d).length > 0).sort(name);
    const fixable = new Set([...fix, ...extra]).size;
    const rank = (d: CheckedDevice) => (d.result === 'wrong' ? 0 : 1) + resultLabel(d);
    const rows = [...(show === 'fix' ? fix : unverified)].sort((a, b) => {
        const by = sort.col === 'name' ? name(a, b) : rank(a).localeCompare(rank(b));
        return (sort.dir === 'asc' ? by : -by) || name(a, b);
    });
    const onSort = (col: Col) => setSort((s) => ({ col, dir: s.col === col && s.dir === 'asc' ? 'desc' : 'asc' }));

    return (
        <div className="flex flex-col gap-3">
            <Segments
                label="Show"
                value={show}
                onChange={setShow}
                options={[{ value: 'fix', label: `Can be fixed ${fixable}` }, { value: 'unverified', label: `Can't verify ${unverified.length}` }]}
            />
            {rows.length === 0 && show === 'fix' && extra.length > 0 ? null : rows.length === 0 ? (
                <p className="rounded-2xl bg-white/[0.02] p-5 text-sm text-white/70 ring-1 ring-white/[0.06]">
                    {show === 'fix' ? 'Nothing to fix: everything that could be checked matches.' : 'Everything here could be checked.'}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
                    <table className="w-full min-w-[720px] table-fixed border-collapse">
                        <thead>
                            <tr className="border-b border-white/10">
                                <SortTh col="name" width="w-[30%]" sort={sort} onSort={onSort}>Device</SortTh>
                                <SortTh col="result" width="w-[190px]" sort={sort} onSort={onSort}>Result</SortTh>
                                <th scope="col" className={`${th} w-[35%]`}>Recorded</th>
                                <th scope="col" className={`${th} w-[35%]`}>{show === 'fix' ? 'Found' : 'Why'}</th>
                                <th scope="col" className="w-11"><span className="sr-only">Menu</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((d) => (
                                <tr key={d.id} onContextMenu={rowMenu(menu, d)} className={`group border-b border-white/[0.05] last:border-0 ${selected === d.id || menu.openFor === d.id ? 'bg-white/[0.05]' : 'hover:bg-white/[0.02]'}`}>
                                    <th scope="row" className="px-3 py-2 text-left align-top text-sm font-normal">
                                        <div className="flex min-w-0 items-center gap-2">
                                            <DeviceTypeBadge type={d.device_type} className="h-5 w-8" />
                                            <button type="button" onClick={() => onSelect(d.id)} title={d.name} className="min-w-0 truncate text-left font-semibold text-white hover:underline">
                                                {d.name}
                                            </button>
                                        </div>
                                    </th>
                                    <td className={td}><ResultPill device={d} /></td>
                                    <td className={`${td} break-words`}>{recordedText(d)}</td>
                                    <td className={`${td} break-words`}>{show === 'fix' ? foundText(d) : d.reason}</td>
                                    <RowMenuCell menu={menu} device={d} />
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {show === 'fix' && extra.length > 0 && <ExtraTable devices={extra} selected={selected} onSelect={onSelect} menu={menu} />}
        </div>
    );
}

/** Devices with a link that matches, and another to the same place that lacks its port. */
function ExtraTable({ devices, selected, onSelect, menu }: { devices: CheckedDevice[]; selected: number | null; onSelect: (id: number) => void; menu: DeviceMenuHandle }) {
    return (
        <section className="mt-2 flex flex-col gap-3">
            <div>
                <h2 className="text-sm font-bold text-white">Extra links</h2>
                <p className="text-sm text-white/70">Each of these has a link that matches the network, and another to the same device with no port. That one is probably left over from an import.</p>
            </div>
            <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
                <table className="w-full min-w-[720px] table-fixed border-collapse">
                    <thead>
                        <tr className="border-b border-white/10">
                            <th scope="col" className={`${th} w-[30%]`}>Device</th>
                            <th scope="col" className={`${th} w-[27%]`}>Link that matches</th>
                            <th scope="col" className={`${th} w-[23%]`}>Extra</th>
                            <th scope="col" className={`${th} w-[20%]`}>Delete it from</th>
                                <th scope="col" className="w-11"><span className="sr-only">Menu</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {devices.map((d) => (
                            <tr key={d.id} onContextMenu={rowMenu(menu, d)} className={`group border-b border-white/[0.05] last:border-0 ${selected === d.id || menu.openFor === d.id ? 'bg-white/[0.05]' : 'hover:bg-white/[0.02]'}`}>
                                <th scope="row" className="px-3 py-2 text-left align-top text-sm font-normal">
                                    <div className="flex min-w-0 items-center gap-2">
                                        <DeviceTypeBadge type={d.device_type} className="h-5 w-8" />
                                        <button type="button" onClick={() => onSelect(d.id)} title={d.name} className="min-w-0 truncate text-left font-semibold text-white hover:underline">{d.name}</button>
                                    </div>
                                </th>
                                <td className={`${td} break-words`}>{recordedText(d).split('; ')[0]}</td>
                                <td className={td}><span className="text-amber-300">{extraText(d)}</span></td>
                                <td className={td}><ViewOnMap device={d} /></td>
                                <RowMenuCell menu={menu} device={d} />
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
