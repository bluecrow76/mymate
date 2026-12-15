import type { Operator, OperatorGroup, RestrictedPermission } from '../../../types';

/**
 * Features a restricted operator can be let into beyond the maps (App\Support\RestrictedPermissions),
 * shown as roles in Settings > Operators. Adding a key on the server is enough for it to be listed
 * (under its key); add it here too to give it a proper label and hint.
 */
export const RESTRICTED_PERMISSIONS: { key: RestrictedPermission; label: string; hint: string }[] = [
    { key: 'outages', label: 'Outages', hint: 'the Outages and Availability pages, for the devices on their maps' },
];

/** A role's label and hint; a key the browser doesn't know yet reads as its own name. */
export function roleInfo(key: string): { label: string; hint: string } {
    const known = RESTRICTED_PERMISSIONS.find((p) => p.key === key);
    if (known) return known;
    const label = key.replace(/[._-]+/g, ' ').trim();
    return { label: label.charAt(0).toUpperCase() + label.slice(1), hint: '' };
}

/** Restricted to their maps: by their own setting or by any restricted group (the most restrictive wins). */
export function isRestrictedOperator(user: Operator, groups: OperatorGroup[]): boolean {
    if (user.is_admin) return false;
    return !!user.restricted || groups.some((g) => g.restricted && g.user_ids.includes(user.id));
}

export interface OperatorRole {
    key: string;
    direct: boolean;
    /** Restricted groups of theirs that hold it. */
    via: string[];
    /** False for a grant kept on an operator who isn't restricted: it does nothing yet. */
    active: boolean;
}

/**
 * The roles an operator holds, given directly or through their restricted groups (the server only
 * reads grants from restricted groups). Admins hold none: they have every feature already.
 */
export function operatorRoles(user: Operator, groups: OperatorGroup[], keys: string[]): OperatorRole[] {
    if (user.is_admin) return [];
    const restricted = isRestrictedOperator(user, groups);
    const out: OperatorRole[] = [];
    for (const key of keys) {
        const direct = (user.permissions ?? []).includes(key as RestrictedPermission);
        const via = groups.filter((g) => g.restricted && g.user_ids.includes(user.id) && g.permissions.includes(key as RestrictedPermission)).map((g) => g.name);
        if (direct || via.length > 0) out.push({ key, direct, via, active: restricted });
    }
    return out;
}
