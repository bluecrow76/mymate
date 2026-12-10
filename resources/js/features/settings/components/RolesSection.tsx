import { useMemo, useState } from 'react';
import { MagnifyingGlass, PencilSimple, Plus, ShieldCheck, User as UserIcon, UsersFour, X } from '@phosphor-icons/react';
import { ModalShell } from '../../../components/Dialog';
import { pushToast } from '../../../lib/toast';
import type { Operator, OperatorGroup, RoleMembers } from '../../../types';
import { useRoles, useSaveRole } from '../api/roles';
import { useUsers } from '../api/users';
import { useUserGroups } from '../api/userGroups';
import { isRestrictedOperator, roleInfo } from '../lib/roles';

const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';
const chip = 'flex shrink-0 items-center gap-1 rounded-full bg-white/[0.04] px-2 py-0.5 text-[10px] text-white/55 ring-1 ring-white/10';
const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`;

/**
 * Who a role reaches: each restricted operator who holds it, with how - directly and/or through a
 * restricted group (the server reads grants only from restricted groups, and grants do nothing for
 * someone who isn't restricted).
 */
function reach(userIds: number[], groupIds: number[], users: Operator[], groups: OperatorGroup[]): Map<number, string[]> {
    const out = new Map<number, string[]>();
    const byId = new Map(users.map((u) => [u.id, u]));
    for (const id of userIds) {
        const u = byId.get(id);
        if (u && isRestrictedOperator(u, groups)) out.set(id, ['directly']);
    }
    for (const g of groups) {
        if (!groupIds.includes(g.id) || !g.restricted) continue;
        for (const id of g.user_ids) {
            const u = byId.get(id);
            if (!u || u.is_admin) continue;
            out.set(id, [...(out.get(id) ?? []), `via ${g.name}`]);
        }
    }
    return out;
}

/**
 * Settings > Operators > Roles (admin only): the features a restricted operator can be let into
 * beyond their maps (App\Support\RestrictedPermissions), each with the operators and groups that
 * hold it, editable from the role's side. Same grants as the operator and group editors; a role
 * added on the server is listed here without a browser change.
 */
export function RolesSection() {
    const { data: roles } = useRoles();
    const { data: users } = useUsers();
    const { data: groups } = useUserGroups();
    const [editing, setEditing] = useState<string | null>(null);

    const u = users ?? [];
    const g = groups ?? [];
    const editingRole = roles?.find((r) => r.key === editing) ?? null;

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <ShieldCheck weight="light" className="h-4 w-4 shrink-0 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Roles</h2>
                    <p className="text-xs text-white/40">What restricted operators may use beyond their maps. Admins and unrestricted operators already have every role.</p>
                </div>
            </div>

            <div className="space-y-2">
                {roles?.length === 0 && <p className="px-1 text-xs text-white/35">No roles defined yet.</p>}
                {roles?.map((role) => {
                    const info = roleInfo(role.key);
                    const reached = reach(role.user_ids, role.group_ids, u, g).size;
                    const roleGroups = g.filter((x) => role.group_ids.includes(x.id));
                    const roleUsers = u.filter((x) => role.user_ids.includes(x.id));
                    return (
                        <div key={role.key} className="rounded-xl bg-white/[0.02] px-3 py-2.5 ring-1 ring-white/[0.06]">
                            <div className="flex items-start gap-3">
                                <span className="mt-0.5 grid h-6 w-6 shrink-0 place-items-center rounded-lg bg-violet-500/10 text-violet-300 ring-1 ring-violet-400/20">
                                    <ShieldCheck weight="bold" className="h-3 w-3" />
                                </span>
                                <div className="min-w-0 flex-1">
                                    <p className="text-sm text-white/85">
                                        {info.label}
                                        {info.hint && <span className="text-white/35"> - {info.hint}</span>}
                                    </p>
                                    <p className="mt-0.5 text-[11px] text-white/40">
                                        {reached === 0 ? 'No restricted operator has it yet' : `${plural(reached, 'restricted operator')} have it`}
                                        {` - ${plural(roleGroups.length, 'group')}, ${roleUsers.length} given directly`}
                                    </p>
                                    {roleGroups.length + roleUsers.length > 0 && (
                                        <div className="mt-2 flex flex-wrap gap-1.5">
                                            {roleGroups.map((x) => (
                                                <span key={`g${x.id}`} className={chip} title={x.restricted ? 'Group' : 'Group - not restricted, so this has no effect'}>
                                                    <UsersFour weight="bold" className="h-3 w-3" /> {x.name}
                                                    {!x.restricted && <span className="text-amber-300/70">not restricted</span>}
                                                </span>
                                            ))}
                                            {roleUsers.map((x) => {
                                                const active = isRestrictedOperator(x, g);
                                                return (
                                                    <span key={`u${x.id}`} className={chip} title={active ? 'Operator' : 'Operator - not restricted, so this has no effect yet'}>
                                                        <UserIcon weight="bold" className="h-3 w-3" /> {x.name}
                                                        {!active && <span className="text-amber-300/70">not restricted</span>}
                                                    </span>
                                                );
                                            })}
                                        </div>
                                    )}
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setEditing(role.key)}
                                    title="Edit role"
                                    aria-label={`Edit the ${info.label} role`}
                                    className="rounded-md p-1 text-white/40 hover:bg-white/5 hover:text-white/80"
                                >
                                    <PencilSimple weight="bold" className="h-3.5 w-3.5" />
                                </button>
                            </div>
                        </div>
                    );
                })}
            </div>

            {editingRole && <RoleDialog role={editingRole} users={u} groups={g} onClose={() => setEditing(null)} />}
        </section>
    );
}

/** Edit a role's groups and operators. Changes stay in the dialog until Save role. */
function RoleDialog({ role, users, groups, onClose }: { role: RoleMembers; users: Operator[]; groups: OperatorGroup[]; onClose: () => void }) {
    const save = useSaveRole();
    const info = roleInfo(role.key);
    const [groupIds, setGroupIds] = useState(role.group_ids);
    const [userIds, setUserIds] = useState(role.user_ids);
    const [error, setError] = useState<string | null>(null);

    const reached = useMemo(() => reach(userIds, groupIds, users, groups), [userIds, groupIds, users, groups]);
    const changed = [...groupIds].sort().join() !== [...role.group_ids].sort().join() || [...userIds].sort().join() !== [...role.user_ids].sort().join();
    const groupsOf = (id: number) => groups.filter((x) => x.user_ids.includes(id)).map((x) => x.name);

    function submit() {
        if (save.isPending || !changed) return;
        setError(null);
        save.mutate(
            { key: role.key, user_ids: userIds, group_ids: groupIds },
            {
                onSuccess: () => {
                    pushToast({ title: `${info.label} role updated`, tone: 'up' });
                    onClose();
                },
                onError: (e) => {
                    const errors = (e as { response?: { data?: { errors?: Record<string, string[]>; message?: string } } })?.response?.data;
                    setError(Object.values(errors?.errors ?? {})[0]?.[0] ?? errors?.message ?? 'Couldn\'t save the role.');
                },
            },
        );
    }

    return (
        <ModalShell icon={<ShieldCheck weight="light" className="h-5 w-5" />} title={`Edit role: ${info.label}`} subtitle={info.hint || undefined} wide onClose={onClose}>
            <p className="mb-4 rounded-xl bg-white/[0.02] px-3 py-2 text-[11px] text-white/45 ring-1 ring-white/[0.06]">
                A role only counts for restricted operators: admins and unrestricted operators already have every role. What it shows stays limited to each
                person&apos;s maps.
            </p>

            <div className="space-y-5">
                <Picker
                    label="Groups"
                    note="Every restricted member gets the role, now and as people join."
                    icon={<UsersFour weight="bold" className="h-3 w-3" />}
                    chosen={groupIds}
                    onChange={setGroupIds}
                    items={groups.map((x) => ({
                        id: x.id,
                        name: x.name,
                        detail: `${x.restricted ? plural(x.map_ids.length, 'map') : 'all maps'}, ${plural(x.user_ids.length, 'member')}`,
                        // Upstream only reads grants from restricted groups, so an unrestricted one can't take it.
                        blocked: x.restricted ? null : 'not restricted',
                        flag: x.restricted ? null : 'not restricted',
                    }))}
                />
                <Picker
                    label="Operators"
                    note="For one-offs. Prefer a group where several people need it."
                    icon={<UserIcon weight="bold" className="h-3 w-3" />}
                    chosen={userIds}
                    onChange={setUserIds}
                    items={users.map((x) => ({
                        id: x.id,
                        name: x.name,
                        detail: groupsOf(x.id).join(', '),
                        blocked: x.is_admin ? 'admin' : null,
                        // Kept as upstream keeps it: it does nothing until they're restricted.
                        flag: !x.is_admin && !isRestrictedOperator(x, groups) ? 'not restricted' : null,
                    }))}
                />

                <div className="space-y-1.5">
                    <p className="text-xs font-semibold text-white/70">
                        Who gets it <span className="font-normal text-white/35">{plural(reached.size, 'operator')}</span>
                    </p>
                    {reached.size === 0 ? (
                        <p className="text-xs text-white/30">Nobody yet.</p>
                    ) : (
                        <ul className="max-h-48 divide-y divide-white/[0.04] overflow-y-auto rounded-xl bg-white/[0.02] px-3 py-1 ring-1 ring-white/[0.06]">
                            {users
                                .filter((x) => reached.has(x.id))
                                .map((x) => (
                                    <li key={x.id} className="flex items-center gap-2 py-1 text-xs">
                                        <span className="grid h-5 w-5 shrink-0 place-items-center rounded-md bg-white/[0.05] text-[9px] font-bold text-white/50">
                                            {x.name.trim().charAt(0).toUpperCase() || '?'}
                                        </span>
                                        <span className="min-w-0 flex-1 truncate text-white/75">{x.name}</span>
                                        <span className="shrink-0 text-white/35">{reached.get(x.id)!.join(', ')}</span>
                                    </li>
                                ))}
                        </ul>
                    )}
                </div>
            </div>

            {error && <p className="mt-3 text-xs text-rose-400/90">{error}</p>}
            <div className="mt-5 flex items-center justify-end gap-2">
                {changed && <span className="mr-auto text-[11px] text-amber-300/80">Unsaved changes</span>}
                <button type="button" onClick={onClose} className="rounded-full px-4 py-2 text-sm font-medium text-white/60 hover:text-white/90">
                    Cancel
                </button>
                <button
                    type="button"
                    onClick={submit}
                    disabled={save.isPending || !changed}
                    className="rounded-full bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {save.isPending ? 'Saving...' : 'Save role'}
                </button>
            </div>
        </ModalShell>
    );
}

interface PickItem {
    id: number;
    name: string;
    detail: string;
    /** Why it can't be added (shown instead of the plus), or null. */
    blocked: string | null;
    /** A warning shown next to the plus and on its chip: can be added, but has no effect yet. */
    flag: string | null;
}

/** Chosen items as removable chips, then a search over the rest with an add button each. */
function Picker({ label, note, icon, chosen, onChange, items }: { label: string; note: string; icon: React.ReactNode; chosen: number[]; onChange: (ids: number[]) => void; items: PickItem[] }) {
    const [query, setQuery] = useState('');
    const q = query.trim().toLowerCase();
    const picked = items.filter((x) => chosen.includes(x.id));
    const options = items.filter((x) => !chosen.includes(x.id) && (!q || x.name.toLowerCase().includes(q) || x.detail.toLowerCase().includes(q)));

    return (
        <div className="space-y-2">
            <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                <p className="text-xs font-semibold text-white/70">
                    {label} <span className="font-normal text-white/35">{picked.length}</span>
                </p>
                <p className="text-[11px] text-white/35">{note}</p>
            </div>
            <div className="flex min-h-[28px] flex-wrap gap-1.5">
                {picked.length === 0 && <span className="py-1 text-xs text-white/30">No {label.toLowerCase()} yet.</span>}
                {picked.map((x) => (
                    <span key={x.id} className="flex items-center gap-1.5 rounded-full bg-emerald-500/15 py-1 pl-2.5 pr-1 text-xs text-emerald-200 ring-1 ring-emerald-400/30">
                        {icon} {x.name}
                        {(x.flag ?? x.blocked) && <span className="text-[10px] text-amber-300/80">{x.flag ?? x.blocked}</span>}
                        <button
                            type="button"
                            onClick={() => onChange(chosen.filter((id) => id !== x.id))}
                            aria-label={`Remove ${x.name}`}
                            className="grid h-5 w-5 place-items-center rounded-full text-emerald-200/60 hover:bg-emerald-400/20 hover:text-emerald-100"
                        >
                            <X weight="bold" className="h-3 w-3" />
                        </button>
                    </span>
                ))}
            </div>
            <div className="relative">
                <MagnifyingGlass className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-white/30" />
                <input
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder={`Add ${label === 'Groups' ? 'a group' : 'an operator'}...`}
                    autoComplete="off"
                    className="w-full rounded-xl bg-white/[0.03] py-2 pl-8 pr-3 text-sm text-white placeholder:text-white/30 outline-none ring-1 ring-white/10 focus:ring-emerald-400/40"
                />
            </div>
            <div className="max-h-40 space-y-0.5 overflow-y-auto rounded-xl bg-white/[0.02] p-1 ring-1 ring-white/[0.06]">
                {options.length === 0 && <p className="px-2 py-1.5 text-xs text-white/30">{q ? 'No match.' : 'Everyone is already in.'}</p>}
                {options.map((x) => (
                    <button
                        key={x.id}
                        type="button"
                        disabled={x.blocked !== null}
                        onClick={() => onChange([...chosen, x.id])}
                        title={x.blocked ? `Can't be added: ${x.blocked}` : x.flag ? `Add - ${x.flag}, so it has no effect yet` : 'Add'}
                        className="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-left text-xs text-white/75 hover:bg-white/[0.06] disabled:cursor-not-allowed disabled:text-white/30 disabled:hover:bg-transparent"
                    >
                        <span className="shrink-0 text-white/40">{icon}</span>
                        <span className="min-w-0 flex-1 truncate">
                            {x.name}
                            {x.detail && <span className="text-white/35"> - {x.detail}</span>}
                        </span>
                        {x.blocked ? (
                            <span className="shrink-0 text-[10px] text-white/30">{x.blocked}</span>
                        ) : (
                            <span className="flex shrink-0 items-center gap-1.5">
                                {x.flag && <span className="text-[10px] text-amber-300/80">{x.flag}</span>}
                                <Plus weight="bold" className="h-3.5 w-3.5 text-emerald-300/70" />
                            </span>
                        )}
                    </button>
                ))}
            </div>
        </div>
    );
}
