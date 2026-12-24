import { useMemo, useState } from 'react';
import { CaretDown, CaretRight } from '@phosphor-icons/react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { td, th } from '../../sites/lib/ui';
import type { CheckedDevice } from '../api/topologies';
import { buildTree, extraLinks, extraText, foundText, nodeName, recordedText, type TreeNode } from '../lib/tree';
import { RowMenuCell, rowMenu, type DeviceMenuHandle } from './DeviceMenu';
import { ResultPills } from './ResultPill';

/** The network as found, one row a device, with what's recorded beside it. */
export function TreeTable({ devices, selected, onSelect, menu }: { devices: CheckedDevice[]; selected: number | null; onSelect: (id: number) => void; menu: DeviceMenuHandle }) {
    const [open, setOpen] = useState<ReadonlySet<string>>(new Set());
    const [closed, setClosed] = useState<ReadonlySet<string>>(new Set());
    const tree = useMemo(() => buildTree(devices, open), [devices, open]);

    const rows: { node: TreeNode; level: number }[] = [];
    const walk = (nodes: TreeNode[], level: number) => {
        for (const node of nodes) {
            rows.push({ node, level });
            if (!closed.has(node.key)) walk(node.children, level + 1);
        }
    };
    walk(tree, 0);

    const flip = (set: ReadonlySet<string>, key: string) => {
        const next = new Set(set);
        if (!next.delete(key)) next.add(key);
        return next;
    };

    return (
        <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
            <table className="w-full min-w-[820px] table-fixed border-collapse">
                <thead>
                    <tr className="border-b border-white/10">
                        <th scope="col" className={`${th} w-[42%]`}>Device</th>
                        <th scope="col" className={`${th} w-[29%]`}>Recorded in My Mate</th>
                        <th scope="col" className={`${th} w-[29%]`}>Found on the network</th>
                        <th scope="col" className={`${th} w-[150px]`}>Result</th>
                        <th scope="col" className="w-11"><span className="sr-only">Menu</span></th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map(({ node, level }) => {
                        const d = node.device;
                        const folds = node.group !== null || node.children.length > 0;
                        const isOpen = node.group ? open.has(node.key) : !closed.has(node.key);
                        const name = nodeName(node);
                        return (
                            <tr key={node.key} onContextMenu={node.group ? undefined : rowMenu(menu, d)} className={`group border-b border-white/[0.05] last:border-0 ${!node.group && (selected === d.id || menu.openFor === d.id) ? 'bg-white/[0.05]' : 'hover:bg-white/[0.02]'}`}>
                                <th scope="row" className="px-3 py-2 text-left align-middle text-sm font-normal">
                                    <div className="flex min-w-0 items-center gap-2" style={{ paddingLeft: level * 20 }}>
                                        {folds ? (
                                            <button
                                                type="button"
                                                aria-expanded={isOpen}
                                                aria-label={`${isOpen ? 'Fold' : 'Unfold'} ${name}`}
                                                onClick={() => (node.group ? setOpen(flip(open, node.key)) : setClosed(flip(closed, node.key)))}
                                                className="grid h-5 w-5 shrink-0 place-items-center rounded text-white/55 hover:text-white"
                                            >
                                                {isOpen ? <CaretDown className="h-3.5 w-3.5" /> : <CaretRight className="h-3.5 w-3.5" />}
                                            </button>
                                        ) : (
                                            <span className="h-5 w-5 shrink-0" />
                                        )}
                                        <DeviceTypeBadge type={d.device_type} className="h-5 w-8" />
                                        <button
                                            type="button"
                                            onClick={() => (node.group ? setOpen(flip(open, node.key)) : onSelect(d.id))}
                                            className="min-w-0 truncate text-left font-semibold text-white hover:underline"
                                            title={name}
                                        >
                                            {name}
                                        </button>
                                    </div>
                                </th>
                                <td className={`${td} break-words`}>
                                    {node.group || d.result === 'top' ? '' : recordedText(d)}
                                    {!node.group && extraLinks(d).length > 0 && <div className="text-xs text-amber-300">+ {extraText(d)}</div>}
                                </td>
                                <td className={`${td} break-words`}>{node.group ? (d.found ? `On ${d.found.device.name}` : 'Not found') : foundText(d)}</td>
                                <td className={td}><ResultPills device={d} /></td>
                                <RowMenuCell menu={menu} device={node.group ? null : d} />
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}
