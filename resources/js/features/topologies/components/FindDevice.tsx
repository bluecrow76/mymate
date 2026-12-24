import { MagnifyingGlass } from '@phosphor-icons/react';
import { useEffect, useMemo, useRef, useState, type KeyboardEvent } from 'react';
import { StatusDot } from '../../../components/StatusDot';
import type { CheckedDevice } from '../api/topologies';

/** Finds a device on the diagram by name or address, like the maps' search. `/` jumps to it. */
export function FindDevice({ devices, onFind }: { devices: CheckedDevice[]; onFind: (id: number) => void }) {
    const input = useRef<HTMLInputElement>(null);
    const [q, setQ] = useState('');
    const [open, setOpen] = useState(false);
    const [at, setAt] = useState(0);
    const query = q.trim().toLowerCase();
    const matches = useMemo(
        () => (query ? devices.filter((d) => d.name.toLowerCase().includes(query) || (d.mgmt_ip ?? '').includes(query)).slice(0, 8) : []),
        [devices, query],
    );

    useEffect(() => {
        const onKey = (e: globalThis.KeyboardEvent) => {
            if (e.key !== '/' || e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return;
            if ((e.target as HTMLElement).closest?.('input, textarea, select, [contenteditable=true]') || document.querySelector('[role=dialog], [role=menu]')) return;
            e.preventDefault(); // keeps the / out of the box, and Firefox's quick find away
            input.current?.focus();
            input.current?.select();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const pick = (d: CheckedDevice) => {
        setQ(d.name);
        input.current?.blur();
        onFind(d.id);
    };
    const onKeyDown = (e: KeyboardEvent) => {
        e.stopPropagation();
        const step = { ArrowDown: 1, ArrowUp: -1 }[e.key];
        if (e.key === 'Escape') input.current?.blur();
        else if (e.key === 'Enter' && matches[at]) pick(matches[at]);
        else if (step && matches.length > 0) setAt((i) => (i + step + matches.length) % matches.length);
        else return;
        e.preventDefault();
    };

    return (
        <div className="relative">
            <label className="flex items-center gap-1.5 rounded-full bg-surface/80 px-3 py-1.5 ring-1 ring-white/10 backdrop-blur-xl focus-within:ring-white/40">
                <MagnifyingGlass weight="bold" className="h-3.5 w-3.5 shrink-0 text-white/55" />
                <input
                    ref={input}
                    value={q}
                    onChange={(e) => { setQ(e.target.value); setAt(0); setOpen(true); }}
                    onFocus={() => setOpen(true)}
                    onBlur={() => setOpen(false)}
                    onKeyDown={onKeyDown}
                    aria-label="Find a device"
                    placeholder="Find a device... (/)"
                    className="w-36 bg-transparent text-xs text-white outline-none placeholder:text-white/50"
                />
            </label>
            {open && query && (
                <div className="absolute right-0 top-full z-20 mt-2 w-72 rounded-2xl bg-surface/95 p-1.5 shadow-[0_20px_60px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl">
                    {matches.length === 0 && <p className="px-2.5 py-2 text-center text-xs text-white/60">No devices match "{q}".</p>}
                    {matches.map((d, i) => (
                        <button
                            key={d.id}
                            type="button"
                            tabIndex={-1}
                            onMouseDown={(e) => e.preventDefault()} // the box keeps the focus until the click lands
                            onClick={() => pick(d)}
                            onMouseEnter={() => setAt(i)}
                            className={`flex w-full items-center gap-2 rounded-xl px-2.5 py-1.5 text-left text-xs ${i === at ? 'bg-white/10 text-white' : 'text-white/80'}`}
                        >
                            <StatusDot status={d.status} paused={d.paused} pausedAt={d.facts.paused_at} />
                            <span className="min-w-0 flex-1 truncate">{d.name}</span>
                            <span className="shrink-0 font-mono text-[11px] text-white/60">{d.mgmt_ip}</span>
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}
