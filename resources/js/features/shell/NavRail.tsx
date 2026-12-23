import { MapTrifold, GlobeHemisphereWest, Buildings, TreeStructure, SquaresFour, ListDashes, MagnifyingGlass, ChartLine, Wind, Wrench, Warning, Pulse, Bell, ArrowCircleUp, Archive, Scroll, GearSix, DownloadSimple, X, CaretDoubleLeft, CaretDoubleRight, type Icon } from '@phosphor-icons/react';
import { useView, setView, useNavOpen, setNavOpen, useNavCollapsed, setNavCollapsed, type View } from '../../lib/shellStore';
import { useUpdateCheck } from '../settings/api/updateCheck';
import { MapLegend } from './MapLegend';
import { useCurrentUser } from '../auth/api/auth';
import { useEffect, useId, useRef, useState, type CSSProperties, type KeyboardEvent as ReactKeyboardEvent } from 'react';
import { isUncovered, useAppKey } from '../../lib/appKeys';
import { useEscapeToClose } from '../../lib/useEscapeToClose';

type NavItem = { id: View; label: string; icon: Icon };

/** The menu, in labelled sections. A section whose items are all hidden from this operator is
 *  left out, heading and all. */
const SECTIONS: { title: string; items: NavItem[] }[] = [
    {
        title: 'Network',
        items: [
            { id: 'dashboard', label: 'Dashboard', icon: SquaresFour },
            { id: 'devices', label: 'Devices', icon: ListDashes },
            { id: 'map', label: 'Maps', icon: MapTrifold },
            { id: 'geo', label: 'Geo map', icon: GlobeHemisphereWest },
            { id: 'sites', label: 'Sites', icon: Buildings },
            { id: 'topologies', label: 'Topologies', icon: TreeStructure },
        ],
    },
    {
        title: 'Analysis',
        items: [
            { id: 'availability', label: 'Availability', icon: Pulse },
            { id: 'graphs', label: 'Graphs', icon: ChartLine },
            { id: 'smokeshow', label: 'Smokeshow', icon: Wind },
            { id: 'tools', label: 'Tools', icon: Wrench },
        ],
    },
    {
        title: 'Monitoring',
        items: [
            { id: 'alerts', label: 'Alerts', icon: Bell },
            { id: 'outages', label: 'Outages', icon: Warning },
            { id: 'syslog', label: 'Syslog', icon: Scroll },
        ],
    },
    {
        title: 'Admin',
        items: [
            { id: 'backups', label: 'Backups', icon: Archive },
            { id: 'discovery', label: 'Discovery', icon: MagnifyingGlass },
            { id: 'import', label: 'Import', icon: DownloadSimple },
            { id: 'upgrades', label: 'Upgrades', icon: ArrowCircleUp },
            { id: 'settings', label: 'Settings', icon: GearSix },
        ],
    },
];

const ITEMS: NavItem[] = SECTIONS.flatMap((s) => s.items);

/** A page's name as the nav shows it, for the top bar's breadcrumb. The device page sits under Devices. */
export function viewLabel(view: View): string {
    const id = view === 'device' ? 'devices' : view === 'mapAvailability' ? 'map' : view;
    return ITEMS.find((it) => it.id === id)?.label ?? '';
}

/*
 * Keyboard (G, app-wide; see lib/appKeys and the "Go to" keys in topology/lib/shortcuts):
 * - G moves focus into the menu, onto the current page's item. A fixed column just takes focus;
 *   a drawer (narrow screen, or the column folded away) opens first.
 * - In the menu: Up / Down (wrapping), Home / End, a letter jumps to the next item starting with
 *   it, Enter or Space opens the page (a button click) and leaves the menu.
 * - Esc leaves the menu (closing the drawer) and puts focus back where it was before G.
 */

// Where focus was before G, so Esc can put it back.
let returnFocus: HTMLElement | null = null;

function rememberFocus() {
    const el = document.activeElement;
    returnFocus = el instanceof HTMLElement && el !== document.body ? el : null;
}

/** Leave the menu: focus goes back to where it was before G, else to nothing (so the map keys work). */
function leaveNav() {
    const el = returnFocus;
    returnFocus = null;
    if (el && el.isConnected) el.focus({ preventScroll: true });
    else if (document.activeElement instanceof HTMLElement) document.activeElement.blur();
}

/** Focus the current page's item in `nav` (or its first item). */
function focusCurrentItem(nav: HTMLElement | null) {
    const item = nav?.querySelector<HTMLElement>('[data-nav-item][data-active]') ?? nav?.querySelector<HTMLElement>('[data-nav-item]');
    item?.focus();
}

/** Arrow keys, Home / End, letters and Esc while focus is on a menu item. */
function onMenuKeyDown(e: ReactKeyboardEvent<HTMLDivElement>) {
    if (e.ctrlKey || e.metaKey || e.altKey || e.nativeEvent.isComposing) return;
    const items = Array.from(e.currentTarget.querySelectorAll<HTMLElement>('[data-nav-item]'));
    const i = items.indexOf(document.activeElement as HTMLElement);
    if (i < 0) return;
    const n = items.length;
    let next = -1;
    if (e.key === 'ArrowDown') next = (i + 1) % n;
    else if (e.key === 'ArrowUp') next = (i - 1 + n) % n;
    else if (e.key === 'Home') next = 0;
    else if (e.key === 'End') next = n - 1;
    else if (e.key === 'Escape') {
        // The column only: an open drawer gets Esc first, through useEscapeToClose.
        e.preventDefault();
        leaveNav();
        return;
    } else if (e.key.length === 1 && /\p{L}/u.test(e.key)) {
        // The next item after this one whose name starts with the letter, so D cycles
        // Dashboard, Devices, Discovery.
        const ch = e.key.toLocaleLowerCase();
        for (let k = 1; k <= n; k++) {
            const j = (i + k) % n;
            if (items[j].dataset.label?.toLocaleLowerCase().startsWith(ch)) {
                next = j;
                break;
            }
        }
        e.preventDefault(); // a letter never falls through to the page's own keys
    }
    if (next < 0) return;
    e.preventDefault();
    items[next].focus();
}

/** The nav body - shared by the desktop rail and the mobile drawer so the two stay
 *  in lock-step. Tapping an item navigates and closes the drawer (a no-op at lg+).
 *  On a short screen (the `short` variant, see app.css) the rows tighten, and the drawer swaps the
 *  map legend and server box for a single version line, so the menu fits most phones without
 *  scrolling; the drawer scrolls for the rest. */
function NavContent({ outageCount, alertCount, collapsible = false }: { outageCount: number; alertCount: number; collapsible?: boolean }) {
    const view = useView();
    const { data: me } = useCurrentUser();
    // The column and the drawer both render this, so the section headings' ids need a prefix each.
    const idPrefix = useId();
    // Outages (and Availability, which shows the same data) is hidden from a restricted operator who
    // hasn't been given it (directly or by a group).
    // Syslog isn't open to a restricted operator at all (messages from unassigned senders can't be
    // scoped to their maps), and neither is Topologies: a check names devices from the whole site.
    const shown = (it: NavItem) => ((it.id !== 'outages' && it.id !== 'availability') || me?.can_view_outages !== false) && ((it.id !== 'syslog' && it.id !== 'topologies') || me?.restricted !== true);
    const sections = SECTIONS.map((s) => ({ ...s, items: s.items.filter(shown) })).filter((s) => s.items.length > 0);
    // This install's version, from the update-check endpoint (VERSION file / MYMATE_VERSION).
    const { data: update } = useUpdateCheck();
    const version = update?.current ? (update.current === 'dev' ? 'dev' : `v${update.current}`) : '';

    return (
        <>
            {/* The keys (onMenuKeyDown) are on the wrapper, so Up / Down run across the sections. */}
            <div className="mm-navsections flex flex-col gap-3.5 short:gap-2.5" data-nav-menu onKeyDown={onMenuKeyDown}>
                {sections.map((section, i) => (
                    <div key={section.title} role="group" aria-labelledby={`${idPrefix}-${i}`} className="mm-navsection flex flex-col" style={{ '--nav-rows': section.items.length } as CSSProperties}>
                        <div className="flex items-center justify-between">
                            <p id={`${idPrefix}-${i}`} className={`mm-nav-heading px-2 pb-1 text-[10px] font-medium uppercase tracking-[0.2em] text-white/40 ${i === 0 ? 'pt-1' : ''}`}>
                                {section.title}
                            </p>
                            {/* The desktop rail only: fold the menu into the top bar's hamburger. */}
                            {collapsible && i === 0 && (
                                <button
                                    onClick={() => setNavCollapsed(true)}
                                    title="Collapse menu"
                                    aria-label="Collapse menu"
                                    className="rounded-lg p-1 text-white/35 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/80"
                                >
                                    <CaretDoubleLeft weight="bold" className="h-3.5 w-3.5" />
                                </button>
                            )}
                        </div>
                        <ul className="space-y-0.5">
                            {section.items.map((it) => {
                                const active = view === it.id || (view === 'device' && it.id === 'devices') || (view === 'mapAvailability' && it.id === 'map');
                                const Icon = it.icon;
                                return (
                                    <li key={it.id}>
                                        <button
                                            onClick={(e) => {
                                                setView(it.id);
                                                setNavOpen(false);
                                                // Opened from the keyboard (Enter / Space): leave the menu, so the
                                                // new page's keys work straight away.
                                                if (e.detail === 0) {
                                                    returnFocus = null;
                                                    e.currentTarget.blur();
                                                }
                                            }}
                                            data-nav-item
                                            data-label={it.label}
                                            data-active={active || undefined}
                                            aria-current={active ? 'page' : undefined}
                                            className={`mm-nav group flex w-full items-center gap-3 rounded-xl px-3 py-2 text-sm transition-all duration-300 ease-fluid short:py-1.5 focus-visible:bg-emerald-400/10 focus-visible:text-white focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-emerald-400 ${
                                                active
                                                    ? 'bg-white/[0.06] text-white ring-1 ring-white/10'
                                                    : 'text-white/55 hover:bg-white/[0.03] hover:text-white/85'
                                            }`}
                                        >
                                            <Icon
                                                weight={active ? 'fill' : 'light'}
                                                className={`h-[18px] w-[18px] ${active ? 'text-emerald-300' : ''}`}
                                            />
                                            <span className="flex-1 text-left">{it.label}</span>
                                            {it.id === 'outages' && outageCount > 0 ? (
                                                <span className="mm-badge rounded-full bg-amber-500/20 px-1.5 text-[10px] font-semibold tabular-nums text-amber-300 ring-1 ring-amber-400/20">
                                                    {outageCount}
                                                </span>
                                            ) : null}
                                            {it.id === 'alerts' && alertCount > 0 ? (
                                                <span title="Alerts firing now" className="mm-badge mm-badge-rose rounded-full bg-rose-500/20 px-1.5 text-[10px] font-semibold tabular-nums text-rose-300 ring-1 ring-rose-400/20">
                                                    {alertCount}
                                                </span>
                                            ) : null}
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                ))}
            </div>

            {/* In the drawer on a short screen: the version alone, in place of the legend and box. */}
            <p className={`mt-auto hidden px-2 font-mono text-[10px] text-white/30 ${collapsible ? '' : 'short:block'}`}>my-mate {version || '...'}</p>
            <div className={`mt-auto space-y-4 ${collapsible ? '' : 'short:hidden'}`}>
                <MapLegend />
                <div className="mm-sysbox rounded-xl bg-white/[0.02] p-3 font-mono text-[10px] leading-relaxed text-white/30 ring-1 ring-white/[0.06]">
                    <div>server - my-mate</div>
                    <div>fping 5s - snmp 12s</div>
                    <div>my-mate {version || '...'}</div>
                </div>
            </div>
        </>
    );
}

/** Left workspace rail - switches the active view; legend + engine footer pinned to the bottom.
 *  Responsive: a static column at `lg`+, a hamburger-triggered off-canvas drawer below. The
 *  user can also collapse the column, and the drawer then serves wide screens too.
 *  `outageCount` is the live number of ongoing outages (badge), `alertCount` the alerts firing now,
 *  both passed from AppShell. */
export function NavRail({ outageCount = 0, alertCount = 0 }: { outageCount?: number; alertCount?: number }) {
    const navOpen = useNavOpen();
    // Folded away by the user: the drawer + hamburger then serve wide screens too.
    const collapsed = useNavCollapsed();
    const columnRef = useRef<HTMLElement>(null);
    const drawerRef = useRef<HTMLElement>(null);
    // Bumped by G when it opens the drawer: focus its current item once it's rendered (not inert).
    const [focusDrawer, setFocusDrawer] = useState(0);

    useEffect(() => {
        if (focusDrawer && navOpen) focusCurrentItem(drawerRef.current);
    }, [focusDrawer, navOpen]);

    // Esc closes the drawer, however it was opened.
    useEscapeToClose(() => {
        setNavOpen(false);
        leaveNav();
    }, navOpen);

    useAppKey((e) => {
        if (e.key !== 'g' && e.key !== 'G') return false;
        // Already in the menu: G is a letter there (Geo map, Graphs), handled by onMenuKeyDown.
        if (e.target instanceof Element && e.target.closest('[data-nav-menu]')) return false;
        if (isUncovered(columnRef.current)) {
            rememberFocus();
            focusCurrentItem(columnRef.current);
            return true;
        }
        if (navOpen && isUncovered(drawerRef.current)) {
            // Opened with the mouse, focus still on the page.
            rememberFocus();
            focusCurrentItem(drawerRef.current);
            return true;
        }
        if (!navOpen && isUncovered(document.querySelector('[data-nav-toggle]'))) {
            rememberFocus();
            setNavOpen(true);
            setFocusDrawer((n) => n + 1);
            return true;
        }
        return false;
    });

    return (
        <>
            {/* Desktop / large screens: a static column in the shell row. */}
            <nav ref={columnRef} className={`mm-navrail z-10 hidden min-h-0 w-52 shrink-0 flex-col gap-6 overflow-y-auto border-r border-white/10 bg-white/[0.02] p-3 backdrop-blur-2xl ${collapsed ? '' : 'lg:flex'}`}>
                <NavContent outageCount={outageCount} alertCount={alertCount} collapsible />
            </nav>

            {/* Phone / tablet: an off-canvas drawer (below lg) that slides in over the map.
                Always mounted so it can animate; pointer-events gated while closed. */}
            <div
                className={`fixed inset-0 z-40 ${collapsed ? '' : 'lg:hidden'} ${navOpen ? '' : 'pointer-events-none'}`}
                aria-hidden={!navOpen}
                inert={!navOpen}
            >
                <div
                    className={`absolute inset-0 bg-black/60 backdrop-blur-sm transition-opacity duration-300 ease-fluid ${
                        navOpen ? 'opacity-100' : 'opacity-0'
                    }`}
                    onClick={() => setNavOpen(false)}
                />
                <nav
                    ref={drawerRef}
                    className={`absolute inset-y-0 left-0 flex w-64 max-w-[80vw] flex-col gap-6 short:gap-4 overflow-y-auto overscroll-contain border-r border-white/10 bg-surface/95 p-3 pt-[max(0.75rem,env(safe-area-inset-top))] pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_30px_80px_-20px_rgba(0,0,0,0.9)] backdrop-blur-2xl transition-transform duration-300 ease-fluid ${
                        navOpen ? 'translate-x-0' : '-translate-x-full'
                    }`}
                >
                    <button
                        onClick={() => setNavOpen(false)}
                        title="Close menu"
                        className="absolute right-2 top-2 rounded-lg p-1.5 text-white/40 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/80"
                    >
                        <X weight="bold" className="h-4 w-4" />
                    </button>
                    {/* Folded away on a wide screen: put the menu back as a fixed column. Below lg
                        there's no room for one, so it's offered at lg+ only. */}
                    {collapsed && (
                        <button
                            onClick={() => setNavCollapsed(false)}
                            title="Keep menu open"
                            aria-label="Keep menu open"
                            className="absolute right-10 top-2 hidden rounded-lg p-1.5 text-white/40 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/80 lg:block"
                        >
                            <CaretDoubleRight weight="bold" className="h-4 w-4" />
                        </button>
                    )}
                    <NavContent outageCount={outageCount} alertCount={alertCount} />
                </nav>
            </div>
        </>
    );
}
