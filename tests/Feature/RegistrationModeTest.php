<?php

namespace Tests\Feature;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationModeTest extends TestCase
{
    use RefreshDatabase;

    private function registrationData(string $email = 'newbie@example.com'): array
    {
        return ['name' => 'New Person', 'email' => $email, 'password' => 'password', 'password_confirmation' => 'password'];
    }

    /** An install that already has a user, plus an open invitation token. */
    private function installWithInvitation(): string
    {
        $owner = User::factory()->create();
        $workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $owner->id]);

        [, $token] = WorkspaceInvitation::issue($workspace, 'newbie@example.com', WorkspaceRole::Member, $owner);

        return $token;
    }

    public function test_open_mode_lets_anyone_register()
    {
        config(['gateway.registration' => 'open']);
        User::factory()->create();

        $this->get('/register')->assertOk();
        $this->post('/register', $this->registrationData())->assertRedirect();

        $this->assertDatabaseHas('users', ['email' => 'newbie@example.com']);
    }

    public function test_invite_mode_sends_strangers_to_the_login_page_with_an_explanation()
    {
        config(['gateway.registration' => 'invite']);
        User::factory()->create();

        $this->get('/register')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');
    }

    public function test_invite_mode_also_blocks_the_form_submission()
    {
        config(['gateway.registration' => 'invite']);
        User::factory()->create();

        $this->post('/register', $this->registrationData())->assertRedirect(route('login'));

        $this->assertDatabaseMissing('users', ['email' => 'newbie@example.com']);
    }

    public function test_invite_mode_lets_a_valid_invitation_holder_register()
    {
        config(['gateway.registration' => 'invite']);
        $token = $this->installWithInvitation();

        $this->withSession(['pending_invitation' => $token])->get('/register')->assertOk();

        $this->withSession(['pending_invitation' => $token])
            ->post('/register', $this->registrationData())
            ->assertRedirect();

        $this->assertDatabaseHas('users', ['email' => 'newbie@example.com']);
    }

    public function test_invite_mode_rejects_made_up_expired_and_used_tokens()
    {
        config(['gateway.registration' => 'invite']);
        $token = $this->installWithInvitation();

        $this->withSession(['pending_invitation' => 'madeuptoken123'])->get('/register')->assertRedirect(route('login'));

        $invitation = WorkspaceInvitation::sole();
        $invitation->update(['expires_at' => now()->subMinute()]);
        $this->withSession(['pending_invitation' => $token])->get('/register')->assertRedirect(route('login'));

        $invitation->update(['expires_at' => now()->addDay(), 'accepted_at' => now()]);
        $this->withSession(['pending_invitation' => $token])->get('/register')->assertRedirect(route('login'));
    }

    public function test_closed_mode_hides_registration_even_from_invitation_holders()
    {
        config(['gateway.registration' => 'closed']);
        $token = $this->installWithInvitation();

        $this->get('/register')->assertNotFound();
        $this->withSession(['pending_invitation' => $token])->get('/register')->assertNotFound();
        $this->post('/register', $this->registrationData())->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'newbie@example.com']);
    }

    public function test_an_empty_install_can_always_create_its_first_account()
    {
        foreach (['invite', 'closed'] as $mode) {
            config(['gateway.registration' => $mode]);

            $this->get('/register')->assertOk();
        }
    }

    public function test_an_unknown_mode_fails_closed()
    {
        config(['gateway.registration' => 'typo']);
        User::factory()->create();

        $this->get('/register')->assertRedirect(route('login'));
    }

    public function test_other_pages_are_not_affected()
    {
        config(['gateway.registration' => 'closed']);
        User::factory()->create();

        $this->get('/login')->assertOk();
    }

    public function test_the_invitation_page_only_offers_account_creation_when_registration_is_possible()
    {
        $token = $this->installWithInvitation();

        config(['gateway.registration' => 'closed']);
        $this->get(route('invitations.show', $token))
            ->assertInertia(fn ($page) => $page->where('can_register', false));

        config(['gateway.registration' => 'invite']);
        $this->get(route('invitations.show', $token))
            ->assertInertia(fn ($page) => $page->where('can_register', true));
    }
}
