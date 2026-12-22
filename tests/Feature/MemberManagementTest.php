<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $admin;
    private User $member;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();

        $this->workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $this->owner->id]);
        $this->workspace->members()->attach($this->admin->id, ['role' => 'admin']);
        $this->workspace->members()->attach($this->member->id, ['role' => 'member']);
    }

    private function changeRole(User $as, User $target, string $role)
    {
        return $this->actingAs($as)
            ->put(route('workspaces.members.update', [$this->workspace, $target]), ['role' => $role]);
    }

    private function remove(User $as, User $target)
    {
        return $this->actingAs($as)
            ->delete(route('workspaces.members.destroy', [$this->workspace, $target]));
    }

    private function roleOf(User $user): ?string
    {
        return $this->workspace->members()->where('users.id', $user->id)->first()?->pivot->role;
    }

    public function test_the_owner_can_promote_and_demote()
    {
        $this->changeRole($this->owner, $this->member, 'admin')->assertRedirect();
        $this->assertSame('admin', $this->roleOf($this->member));

        $this->changeRole($this->owner, $this->admin, 'member')->assertRedirect();
        $this->assertSame('member', $this->roleOf($this->admin));
    }

    public function test_the_owner_role_cannot_be_assigned_or_changed()
    {
        $this->changeRole($this->owner, $this->member, 'owner')->assertSessionHasErrors('role');
        $this->changeRole($this->owner, $this->member, 'bogus')->assertSessionHasErrors('role');
        $this->changeRole($this->owner, $this->owner, 'member')->assertForbidden();

        $this->assertSame('owner', $this->roleOf($this->owner));
        $this->assertSame('member', $this->roleOf($this->member));
    }

    public function test_admins_and_members_cannot_change_roles()
    {
        $this->changeRole($this->admin, $this->member, 'admin')->assertForbidden();
        $this->changeRole($this->member, $this->admin, 'member')->assertForbidden();

        $this->assertSame('member', $this->roleOf($this->member));
        $this->assertSame('admin', $this->roleOf($this->admin));
    }

    public function test_changing_the_role_of_someone_outside_the_workspace_is_a_404()
    {
        $this->changeRole($this->owner, User::factory()->create(), 'admin')->assertNotFound();
    }

    public function test_strangers_cannot_change_roles_or_remove_people()
    {
        $stranger = User::factory()->create();

        $this->changeRole($stranger, $this->member, 'admin')->assertNotFound();
        $this->remove($stranger, $this->member)->assertNotFound();

        $this->assertSame('member', $this->roleOf($this->member));
    }

    public function test_the_owner_can_remove_admins_and_members()
    {
        $this->remove($this->owner, $this->admin)->assertRedirect();
        $this->remove($this->owner, $this->member)->assertRedirect();

        $this->assertNull($this->roleOf($this->admin));
        $this->assertNull($this->roleOf($this->member));
    }

    public function test_an_admin_can_remove_members_but_not_admins_or_the_owner()
    {
        $otherAdmin = User::factory()->create();
        $this->workspace->members()->attach($otherAdmin->id, ['role' => 'admin']);

        $this->remove($this->admin, $otherAdmin)->assertForbidden();
        $this->remove($this->admin, $this->owner)->assertForbidden();
        $this->assertSame('admin', $this->roleOf($otherAdmin));
        $this->assertSame('owner', $this->roleOf($this->owner));

        $this->remove($this->admin, $this->member)->assertRedirect();
        $this->assertNull($this->roleOf($this->member));
    }

    public function test_members_cannot_remove_anyone()
    {
        $this->remove($this->member, $this->admin)->assertForbidden();

        $this->assertSame('admin', $this->roleOf($this->admin));
    }

    public function test_nobody_can_remove_themselves_that_way()
    {
        $this->remove($this->owner, $this->owner)->assertForbidden();
        $this->remove($this->admin, $this->admin)->assertForbidden();

        $this->assertSame('owner', $this->roleOf($this->owner));
        $this->assertSame('admin', $this->roleOf($this->admin));
    }

    public function test_removing_someone_outside_the_workspace_is_a_404()
    {
        $this->remove($this->owner, User::factory()->create())->assertNotFound();
    }

    public function test_a_removed_person_loses_access_immediately()
    {
        $this->actingAs($this->member)
            ->get(route('workspaces.events.index', $this->workspace))
            ->assertOk();

        $this->remove($this->owner, $this->member);

        $this->actingAs($this->member)
            ->get(route('workspaces.events.index', $this->workspace))
            ->assertNotFound();
    }
}
