<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserGroup;
use App\Support\EngineLog;
use App\Support\RestrictedAudience;
use App\Support\RestrictedPermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Settings > Operators > Roles: the features a restricted operator can be let into
 * (App\Support\RestrictedPermissions), seen from the feature's side. Each role is one permission
 * key, and its members are the operators and groups whose `permissions` list holds it - the same
 * grants the operator and group editors set, so there's nothing new to store and a key added to
 * RestrictedPermissions shows up here by itself.
 *
 * Admin-only, like the editors. Admins can't be members (they have every role, and their grants are
 * cleared). A grant on an operator or group that isn't restricted is kept, as the editors keep it:
 * it does nothing until they are restricted.
 */
class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        $users = User::query()->whereNotNull('permissions')->get(['id', 'permissions']);
        $groups = UserGroup::query()->whereNotNull('permissions')->get(['id', 'permissions']);

        return response()->json(array_map(fn (string $key) => [
            'key' => $key,
            'user_ids' => self::holders($users, $key),
            'group_ids' => self::holders($groups, $key),
        ], RestrictedPermissions::keys()));
    }

    /** Make exactly these operators and groups the role's members. */
    public function update(Request $request, string $role): JsonResponse
    {
        abort_unless(in_array($role, RestrictedPermissions::keys(), true), 404, 'No such role.');

        $data = $request->validate([
            'user_ids' => ['present', 'array'],
            'user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'group_ids' => ['present', 'array'],
            'group_ids.*' => ['integer', 'distinct', 'exists:user_groups,id'],
        ]);
        $userIds = array_map('intval', $data['user_ids']);
        $groupIds = array_map('intval', $data['group_ids']);

        $admins = User::query()->whereIn('id', $userIds)->where('is_admin', true)->pluck('name');
        if ($admins->isNotEmpty()) {
            throw ValidationException::withMessages([
                'user_ids' => 'Admins already have every role: '.$admins->join(', ').'.',
            ]);
        }

        [$users, $groups] = DB::transaction(fn () => [
            self::sync(User::query(), $role, $userIds),
            self::sync(UserGroup::query(), $role, $groupIds),
        ]);

        EngineLog::warning('auth: role members updated', [
            'actor_id' => $request->user()->id,
            'role' => $role,
            'users_added' => $users['added'],
            'users_removed' => $users['removed'],
            'groups_added' => $groups['added'],
            'groups_removed' => $groups['removed'],
            'ip' => $request->ip(),
        ]);

        RestrictedAudience::forget(); // access changed, as after the operator and group editors

        return response()->json(['key' => $role, 'user_ids' => $userIds, 'group_ids' => $groupIds]);
    }

    /**
     * Add the key to the listed rows that lack it and take it off the others that hold it, leaving
     * their other keys alone. Only rows whose list changes are written.
     *
     * @param  Builder<User>|Builder<UserGroup>  $query
     * @param  list<int>  $ids
     * @return array{added: list<int>, removed: list<int>}
     */
    private static function sync($query, string $key, array $ids): array
    {
        $out = ['added' => [], 'removed' => []];
        $rows = $query->where(fn ($q) => $q->whereIn('id', $ids)->orWhereNotNull('permissions'))->lockForUpdate()->get();
        foreach ($rows as $row) {
            $has = in_array($key, RestrictedPermissions::normalise($row->permissions), true);
            $want = in_array($row->id, $ids, true);
            if ($has === $want) {
                continue;
            }
            $current = (array) ($row->permissions ?? []);
            $row->permissions = RestrictedPermissions::normalise($want ? [...$current, $key] : array_diff($current, [$key]));
            $row->save();
            $out[$want ? 'added' : 'removed'][] = $row->id;
        }

        return $out;
    }

    /**
     * @param  Collection<int, User|UserGroup>  $rows
     * @return list<int>
     */
    private static function holders($rows, string $key): array
    {
        return $rows->filter(fn ($r) => in_array($key, RestrictedPermissions::normalise($r->permissions), true))
            ->map(fn ($r) => (int) $r->id)->sort()->values()->all();
    }
}
