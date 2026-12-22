<?php

namespace Tests\Feature;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InvitationTest extends TestCase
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

    private function invite(User $as, array $data = [])
    {
        return $this->actingAs($as)->post(
            route('workspaces.invitations.store', $this->workspace),
            array_merge(['email' => 'new@example.com', 'role' => 'member'], $data),
        );
    }

    /** @return array{0: WorkspaceInvitation, 1: string} */
    private function issue(string $email = 'new@example.com', WorkspaceRole $role = WorkspaceRole::Member): array
    {
        return WorkspaceInvitation::issue($this->workspace, $email, $role, $this->owner);
    }

    public function test_the_owner_can_invite_an_admin_or_a_member()
    {
        $this->invite($this->owner, ['email' => 'a@example.com', 'role' => 'admin'])
            ->assertRedirect(route('workspaces.settings', $this->workspace))
            ->assertSessionHas('invitation_url');

        $this->invite($this->owner, ['email' => 'm@example.com', 'role' => 'member'])->assertSessionHas('invitation_url');

        $this->assertSame('admin', WorkspaceInvitation::where('email', 'a@example.com')->value('role'));
        $this->assertSame('member', WorkspaceInvitation::where('email', 'm@example.com')->value('role'));
    }

    public function test_only_a_hash_of_the_link_is_stored_and_it_expires_in_a_week()
    {
        $this->invite($this->owner);

        $url = session('invitation_url');
        $token = Str::afterLast($url, '/');
        $invitation = WorkspaceInvitation::sole();

        $this->assertStringContainsString('/invitations/', $url);
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertDatabaseMissing('workspace_invitations', ['token_hash' => $token]);
        $this->assertSame($this->owner->id, $invitation->invited_by);
        $this->assertTrue($invitation->expires_at->between(now()->addDays(6), now()->addDays(8)));
    }

    public function test_the_email_is_stored_in_lowercase()
    {
        $this->invite($this->owner, ['email' => 'Mixed.Case@Example.COM']);

        $this->assertSame('mixed.case@example.com', WorkspaceInvitation::sole()->email);
    }

    public function test_an_admin_can_only_invite_members()
    {
        $this->invite($this->admin, ['role' => 'admin'])->assertSessionHasErrors('role');
        $this->assertSame(0, WorkspaceInvitation::count());

        $this->invite($this->admin, ['role' => 'member'])->assertSessionHasNoErrors();
        $this->assertSame(1, WorkspaceInvitation::count());
    }

    public function test_the_owner_role_cannot_be_invited()
    {
        $this->invite($this->owner, ['role' => 'owner'])->assertSessionHasErrors('role');
    }

    public function test_members_cannot_invite_or_revoke()
    {
        $this->invite($this->member)->assertForbidden();

        [$invitation] = $this->issue();
        $this->actingAs($this->member)
            ->delete(route('workspaces.invitations.destroy', [$this->workspace, $invitation->id]))
            ->assertForbidden();

        $this->assertSame(1, WorkspaceInvitation::count());
    }

    public function test_strangers_cannot_invite_or_revoke()
    {
        $stranger = User::factory()->create();
        [$invitation] = $this->issue();

        $this->invite($stranger)->assertNotFound();
        $this->actingAs($stranger)
            ->delete(route('workspaces.invitations.destroy', [$this->workspace, $invitation->id]))
            ->assertNotFound();
    }

    public function test_the_email_must_be_valid()
    {
        $this->invite($this->owner, ['email' => 'not-an-email'])->assertSessionHasErrors('email');
        $this->invite($this->owner, ['email' => ''])->assertSessionHasErrors('email');
    }

    public function test_people_who_already_belong_cannot_be_invited_again()
    {
        $this->invite($this->owner, ['email' => strtoupper($this->member->email)])->assertSessionHasErrors('email');

        $this->assertSame(0, WorkspaceInvitation::count());
    }

    public function test_inviting_the_same_address_again_replaces_the_earlier_link()
    {
        [, $oldToken] = $this->issue('same@example.com');

        $this->invite($this->owner, ['email' => 'same@example.com']);

        $this->assertSame(1, WorkspaceInvitation::count());
        $this->assertNull(WorkspaceInvitation::findValid($oldToken));
    }

    public function test_there_is_a_limit_on_open_invitations()
    {
        foreach (range(1, 50) as $i) {
            $this->issue("person{$i}@example.com");
        }

        $this->invite($this->owner, ['email' => 'one-too-many@example.com'])->assertSessionHasErrors('email');

        $this->assertSame(50, WorkspaceInvitation::count());
    }

    public function test_an_invitation_can_be_revoked()
    {
        [$invitation, $token] = $this->issue();

        $this->actingAs($this->admin)
            ->delete(route('workspaces.invitations.destroy', [$this->workspace, $invitation->id]))
            ->assertRedirect();

        $this->assertNull(WorkspaceInvitation::findValid($token));
    }

    public function test_an_invitation_of_another_workspace_cannot_be_revoked_through_mine()
    {
        $other = User::factory()->create();
        $otherWorkspace = Workspace::create(['name' => 'Other', 'slug' => 'other', 'owner_id' => $other->id]);
        [$foreign] = WorkspaceInvitation::issue($otherWorkspace, 'x@example.com', WorkspaceRole::Member, $other);

        $this->actingAs($this->owner)
            ->delete(route('workspaces.invitations.destroy', [$this->workspace, $foreign->id]))
            ->assertNotFound();

        $this->assertSame(1, WorkspaceInvitation::count());
    }

    public function test_the_members_page_lists_open_invitations_for_managers()
    {
        $this->issue('open@example.com');
        [$used] = $this->issue('used@example.com');
        $used->update(['accepted_at' => now()]);
        [$expired] = $this->issue('expired@example.com');
        $expired->update(['expires_at' => now()->subMinute()]);

        $this->actingAs($this->owner)
            ->get(route('workspaces.settings', $this->workspace))
            ->assertInertia(fn (Assert $page) => $page
                ->has('invitations', 1)
                ->where('invitations.0.email', 'open@example.com')
                ->missing('invitations.0.token_hash')
            );
    }

    public function test_a_guest_opening_a_valid_link_is_asked_to_log_in_and_the_link_is_remembered()
    {
        [, $token] = $this->issue('new@example.com', WorkspaceRole::Admin);

        $this->get(route('invitations.show', $token))
            ->assertOk()
            ->assertSessionHas('pending_invitation', $token)
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/invitation')
                ->where('status', 'valid')
                ->where('workspace', 'Production')
                ->where('role', 'admin')
                ->where('authenticated', false)
            );
    }

    public function test_a_logged_in_user_can_accept_straight_away()
    {
        [, $token] = $this->issue();
        $newcomer = User::factory()->create();

        $this->actingAs($newcomer)
            ->get(route('invitations.show', $token))
            ->assertSessionMissing('pending_invitation')
            ->assertInertia(fn (Assert $page) => $page
                ->where('status', 'valid')
                ->where('authenticated', true)
            );
    }

    public function test_unknown_expired_and_used_links_all_look_the_same()
    {
        $this->get(route('invitations.show', 'doesnotexist123'))
            ->assertInertia(fn (Assert $page) => $page->component('auth/invitation')->where('status', 'invalid'));

        [$expired, $expiredToken] = $this->issue('a@example.com');
        $expired->update(['expires_at' => now()->subMinute()]);
        $this->get(route('invitations.show', $expiredToken))
            ->assertInertia(fn (Assert $page) => $page->where('status', 'invalid'));

        [$used, $usedToken] = $this->issue('b@example.com');
        $used->update(['accepted_at' => now()]);
        $this->get(route('invitations.show', $usedToken))
            ->assertInertia(fn (Assert $page) => $page->where('status', 'invalid'));
    }

    public function test_accepting_makes_the_user_a_member_with_the_invited_role_and_uses_up_the_link()
    {
        [$invitation, $token] = $this->issue('new@example.com', WorkspaceRole::Admin);
        $newcomer = User::factory()->create();

        $this->actingAs($newcomer)
            ->post(route('invitations.accept', $token))
            ->assertRedirect(route('workspaces.events.index', $this->workspace));

        $this->assertDatabaseHas('workspace_user', [
            'workspace_id' => $this->workspace->id,
            'user_id'      => $newcomer->id,
            'role'         => 'admin',
        ]);
        $this->assertNotNull($invitation->fresh()->accepted_at);

        // single use
        $this->actingAs(User::factory()->create())->post(route('invitations.accept', $token))->assertNotFound();
    }

    public function test_accepting_needs_a_login()
    {
        [, $token] = $this->issue();

        $this->post(route('invitations.accept', $token))->assertRedirect(route('login'));
    }

    public function test_expired_links_cannot_be_accepted()
    {
        [$invitation, $token] = $this->issue();
        $invitation->update(['expires_at' => now()->subMinute()]);

        $this->actingAs(User::factory()->create())->post(route('invitations.accept', $token))->assertNotFound();
    }

    public function test_only_one_of_two_people_racing_for_a_link_gets_in()
    {
        [$invitation] = $this->issue();

        $this->assertNotNull($invitation->acceptFor(User::factory()->create()));
        $this->assertNull($invitation->acceptFor(User::factory()->create()));
    }

    public function test_people_who_already_belong_keep_their_higher_role()
    {
        [, $token] = $this->issue('owner@example.com', WorkspaceRole::Member);

        $this->actingAs($this->owner)
            ->get(route('invitations.show', $token))
            ->assertInertia(fn (Assert $page) => $page
                ->where('status', 'member')
                ->where('workspace_id', $this->workspace->id)
            );

        $this->actingAs($this->owner)->post(route('invitations.accept', $token));

        $this->assertDatabaseHas('workspace_user', [
            'workspace_id' => $this->workspace->id,
            'user_id'      => $this->owner->id,
            'role'         => 'owner',
        ]);
    }

    public function test_the_dashboard_finishes_a_pending_invitation_after_login_or_registration()
    {
        [, $token] = $this->issue('new@example.com', WorkspaceRole::Member);
        $newcomer = User::factory()->create();

        $this->actingAs($newcomer)
            ->withSession(['pending_invitation' => $token])
            ->get('/dashboard')
            ->assertRedirect(route('workspaces.events.index', $this->workspace))
            ->assertSessionMissing('pending_invitation');

        $this->assertDatabaseHas('workspace_user', [
            'workspace_id' => $this->workspace->id,
            'user_id'      => $newcomer->id,
            'role'         => 'member',
        ]);
    }

    public function test_the_dashboard_ignores_and_forgets_an_invalid_pending_invitation()
    {
        $user = User::factory()->create();
        $own = Workspace::create(['name' => 'Mine', 'slug' => 'mine', 'owner_id' => $user->id]);

        $this->actingAs($user)
            ->withSession(['pending_invitation' => 'invalidtoken123'])
            ->get('/dashboard')
            ->assertRedirect(route('workspaces.events.index', $own))
            ->assertSessionMissing('pending_invitation');
    }
}
