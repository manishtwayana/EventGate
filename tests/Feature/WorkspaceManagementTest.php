<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WorkspaceManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $admin;
    private User $member;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        // names sort alphabetically: Alice, Bob, Carol
        $this->owner = User::factory()->create(['name' => 'Alice Owner']);
        $this->admin = User::factory()->create(['name' => 'Bob Admin']);
        $this->member = User::factory()->create(['name' => 'Carol Member']);

        $this->workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $this->owner->id]);
        $this->workspace->members()->attach($this->admin->id, ['role' => 'admin']);
        $this->workspace->members()->attach($this->member->id, ['role' => 'member']);
    }

    public function test_guests_are_redirected_to_the_login_page()
    {
        $this->get(route('workspaces.settings', $this->workspace))->assertRedirect(route('login'));
        $this->get(route('workspaces.create'))->assertRedirect(route('login'));
    }

    public function test_the_create_page_renders()
    {
        $this->actingAs($this->owner)
            ->get(route('workspaces.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('workspaces/create'));
    }

    public function test_creating_a_workspace_makes_the_creator_its_owner()
    {
        $response = $this->actingAs($this->member)
            ->post(route('workspaces.store'), ['name' => 'Staging']);

        $created = Workspace::where('name', 'Staging')->sole();

        $response->assertRedirect(route('workspaces.sources.index', $created))
            ->assertSessionHas('current_workspace', $created->id);

        $this->assertSame($this->member->id, $created->owner_id);
        $this->assertDatabaseHas('workspace_user', [
            'workspace_id' => $created->id,
            'user_id'      => $this->member->id,
            'role'         => 'owner',
        ]);
    }

    public function test_a_workspace_needs_a_reasonable_name()
    {
        $this->actingAs($this->owner)->post(route('workspaces.store'), ['name' => ''])->assertSessionHasErrors('name');
        $this->actingAs($this->owner)->post(route('workspaces.store'), ['name' => Str::repeat('a', 101)])->assertSessionHasErrors('name');
    }

    public function test_two_workspaces_with_the_same_name_get_different_slugs()
    {
        $this->actingAs($this->owner)->post(route('workspaces.store'), ['name' => 'Same']);
        $this->actingAs($this->owner)->post(route('workspaces.store'), ['name' => 'Same']);

        $this->assertSame(2, Workspace::where('name', 'Same')->count());
        $this->assertSame(2, Workspace::where('name', 'Same')->distinct()->count('slug'));
    }

    public function test_the_owner_sees_everything_on_the_members_page()
    {
        $this->actingAs($this->owner)
            ->get(route('workspaces.settings', $this->workspace))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('workspaces/settings')
                ->where('workspace.role', 'owner')
                ->has('members', 3)
                ->where('permissions.owner', true)
                ->where('permissions.manage_members', true)
                ->where('permissions.leave', false)
                ->where('permissions.invitable_roles', ['admin', 'member'])
                ->where('new_invitation_url', null)
                // Alice (you), Bob (admin), Carol (member)
                ->where('members.0.is_you', true)
                ->where('members.0.can_change_role', false)
                ->where('members.0.can_remove', false)
                ->where('members.1.can_change_role', true)
                ->where('members.1.can_remove', true)
                ->where('members.2.can_change_role', true)
                ->where('members.2.can_remove', true)
            );
    }

    public function test_an_admin_can_only_remove_plain_members()
    {
        $this->actingAs($this->admin)
            ->get(route('workspaces.settings', $this->workspace))
            ->assertInertia(fn (Assert $page) => $page
                ->where('workspace.role', 'admin')
                ->where('permissions.owner', false)
                ->where('permissions.manage_members', true)
                ->where('permissions.invitable_roles', ['member'])
                ->where('members.0.can_remove', false)       // the owner
                ->where('members.1.is_you', true)
                ->where('members.1.can_remove', false)
                ->where('members.2.can_change_role', false)  // only owners change roles
                ->where('members.2.can_remove', true)
            );
    }

    public function test_a_member_sees_the_list_but_no_controls_and_no_invitations()
    {
        $this->actingAs($this->member)
            ->get(route('workspaces.settings', $this->workspace))
            ->assertInertia(fn (Assert $page) => $page
                ->has('members', 3)
                ->where('permissions.manage_members', false)
                ->where('permissions.invitable_roles', [])
                ->has('invitations', 0)
                ->where('members.0.can_remove', false)
                ->where('members.1.can_remove', false)
                ->where('members.2.can_remove', false)
                ->where('members.2.can_change_role', false)
            );
    }

    public function test_non_members_get_a_404()
    {
        $this->actingAs(User::factory()->create())
            ->get(route('workspaces.settings', $this->workspace))
            ->assertNotFound();
    }

    public function test_only_the_owner_can_rename_the_workspace()
    {
        $rename = fn (User $as) => $this->actingAs($as)
            ->put(route('workspaces.update', $this->workspace), ['name' => 'Renamed']);

        $rename($this->admin)->assertForbidden();
        $rename($this->member)->assertForbidden();
        $this->assertSame('Production', $this->workspace->fresh()->name);

        $rename($this->owner)->assertRedirect();
        $this->assertSame('Renamed', $this->workspace->fresh()->name);
    }

    public function test_renaming_needs_a_name()
    {
        $this->actingAs($this->owner)
            ->put(route('workspaces.update', $this->workspace), ['name' => ''])
            ->assertSessionHasErrors('name');
    }

    public function test_only_the_owner_can_delete_the_workspace_and_only_after_typing_its_name()
    {
        $source = Source::create(['workspace_id' => $this->workspace->id, 'name' => 'Stripe']);

        $delete = fn (User $as, ?string $confirm) => $this->actingAs($as)
            ->withSession(['current_workspace' => $this->workspace->id])
            ->delete(route('workspaces.destroy', $this->workspace), ['confirm' => $confirm]);

        $delete($this->admin, 'Production')->assertForbidden();
        $delete($this->member, 'Production')->assertForbidden();
        $delete($this->owner, 'wrong name')->assertSessionHasErrors('confirm');
        $this->assertTrue($this->workspace->exists);
        $this->assertNotNull(Workspace::find($this->workspace->id));

        $delete($this->owner, 'Production')
            ->assertRedirect(route('dashboard'))
            ->assertSessionMissing('current_workspace');

        $this->assertNull(Workspace::find($this->workspace->id));
        $this->assertNull(Source::find($source->id));
        $this->assertDatabaseMissing('workspace_user', ['workspace_id' => $this->workspace->id]);
    }

    public function test_members_and_admins_can_leave_but_the_owner_cannot()
    {
        $leave = fn (User $as) => $this->actingAs($as)->post(route('workspaces.leave', $this->workspace));

        $leave($this->owner)->assertForbidden();
        $this->assertDatabaseHas('workspace_user', ['workspace_id' => $this->workspace->id, 'user_id' => $this->owner->id]);

        $leave($this->member)->assertRedirect(route('dashboard'));
        $leave($this->admin)->assertRedirect(route('dashboard'));

        $this->assertDatabaseMissing('workspace_user', ['workspace_id' => $this->workspace->id, 'user_id' => $this->member->id]);
        $this->assertDatabaseMissing('workspace_user', ['workspace_id' => $this->workspace->id, 'user_id' => $this->admin->id]);
    }

    public function test_strangers_cannot_rename_delete_or_leave()
    {
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->put(route('workspaces.update', $this->workspace), ['name' => 'X'])->assertNotFound();
        $this->actingAs($stranger)->delete(route('workspaces.destroy', $this->workspace), ['confirm' => 'Production'])->assertNotFound();
        $this->actingAs($stranger)->post(route('workspaces.leave', $this->workspace))->assertNotFound();

        $this->assertSame('Production', $this->workspace->fresh()->name);
    }
}
