<?php

namespace Tests\Feature;

use App\Models\Map;
use App\Models\User;
use App\Models\UserGroup;
use App\Support\RestrictedPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Settings > Operators > Roles: the restricted-operator features (RestrictedPermissions) listed with
 * the operators and groups that hold them, and edited from the role's side. The grants are the same
 * `permissions` lists the operator and group editors set.
 */
class RoleSettingsTest extends TestCase
{
    use RefreshDatabase;

    /** @param  list<string>  $permissions */
    private function operator(array $permissions = [], bool $restricted = true): User
    {
        return User::factory()->create(['is_admin' => false, 'restricted' => $restricted, 'permissions' => $permissions]);
    }

    /** @param  list<string>  $permissions */
    private function group(array $permissions = [], bool $restricted = true): UserGroup
    {
        $group = new UserGroup(['name' => 'Group '.fake()->unique()->word()]);
        $group->restricted = $restricted;
        $group->permissions = $permissions;
        $group->save();

        return $group;
    }

    public function test_every_role_is_listed_with_its_operators_and_groups(): void
    {
        $this->actingAsUser();
        $with = $this->operator(['outages']);
        $this->operator();
        $group = $this->group(['outages']);
        $this->group();

        $this->getJson('/api/roles')->assertOk()
            ->assertJsonCount(count(RestrictedPermissions::keys()))
            ->assertJsonPath('0.key', 'outages')
            ->assertJsonPath('0.user_ids', [$with->id])
            ->assertJsonPath('0.group_ids', [$group->id]);
    }

    public function test_saving_a_role_adds_and_removes_members_and_keeps_their_other_grants(): void
    {
        $this->actingAsUser();
        $keep = $this->operator(['outages']);
        $drop = $this->operator(['outages']);
        $add = $this->operator();
        $unrestricted = $this->operator([], restricted: false); // kept, as the operator editor keeps it
        $groupIn = $this->group();
        $groupOut = $this->group(['outages']);

        $this->putJson('/api/roles/outages', [
            'user_ids' => [$keep->id, $add->id, $unrestricted->id],
            'group_ids' => [$groupIn->id],
        ])->assertOk()->assertJsonPath('user_ids', [$keep->id, $add->id, $unrestricted->id]);

        $this->assertSame(['outages'], $keep->fresh()->permissions);
        $this->assertSame([], $drop->fresh()->permissions);
        $this->assertSame(['outages'], $add->fresh()->permissions);
        $this->assertSame(['outages'], $unrestricted->fresh()->permissions);
        $this->assertSame(['outages'], $groupIn->fresh()->permissions);
        $this->assertSame([], $groupOut->fresh()->permissions);

        $this->getJson('/api/roles')->assertJsonPath('0.user_ids', [$keep->id, $add->id, $unrestricted->id])
            ->assertJsonPath('0.group_ids', [$groupIn->id]);
    }

    public function test_a_role_given_to_a_group_lets_its_restricted_members_in(): void
    {
        $this->actingAsUser();
        $member = $this->operator();
        $member->maps()->attach(Map::factory()->create()->id);
        $group = $this->group();
        $group->users()->attach($member->id);

        $this->putJson('/api/roles/outages', ['user_ids' => [], 'group_ids' => [$group->id]])->assertOk();

        $this->actingAs($member->fresh());
        $this->getJson('/api/outages')->assertOk();
        $this->getJson('/api/user')->assertJsonPath('can_view_outages', true);
    }

    public function test_emptying_a_role_takes_it_from_everyone(): void
    {
        $this->actingAsUser();
        $user = $this->operator(['outages']);
        $group = $this->group(['outages']);

        $this->putJson('/api/roles/outages', ['user_ids' => [], 'group_ids' => []])->assertOk();

        $this->assertSame([], $user->fresh()->permissions);
        $this->assertSame([], $group->fresh()->permissions);
    }

    public function test_admins_unknown_roles_and_bad_ids_are_refused(): void
    {
        $admin = $this->actingAsUser();
        $put = fn (string $role, array $body) => $this->putJson("/api/roles/{$role}", $body);

        $put('outages', ['user_ids' => [$admin->id], 'group_ids' => []])->assertStatus(422)->assertJsonValidationErrors('user_ids');
        $this->assertEmpty($admin->fresh()->permissions ?? []);
        $put('no-such-role', ['user_ids' => [], 'group_ids' => []])->assertNotFound();
        $put('outages', ['user_ids' => [999999], 'group_ids' => []])->assertStatus(422)->assertJsonValidationErrors('user_ids.0');
        $put('outages', ['user_ids' => [], 'group_ids' => [999999]])->assertStatus(422)->assertJsonValidationErrors('group_ids.0');
        $put('outages', ['group_ids' => []])->assertStatus(422)->assertJsonValidationErrors('user_ids');
    }

    public function test_only_admins_can_see_or_change_roles(): void
    {
        $operator = $this->operator([], restricted: false);
        $this->actingAs($operator);

        $this->getJson('/api/roles')->assertForbidden();
        $this->putJson('/api/roles/outages', ['user_ids' => [$operator->id], 'group_ids' => []])->assertForbidden();
        $this->assertSame([], $operator->fresh()->permissions);
    }
}
