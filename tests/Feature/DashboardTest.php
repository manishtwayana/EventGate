<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_the_dashboard_redirects_to_the_first_workspace()
    {
        $user = User::factory()->create();
        $workspace = Workspace::create([
            'name'     => 'Production',
            'slug'     => 'production',
            'owner_id' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('workspaces.events.index', $workspace));
    }

    public function test_the_dashboard_creates_a_default_workspace_for_new_users()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $workspace = $user->workspaces()->sole();
        $this->assertSame($user->id, $workspace->owner_id);
        $response->assertRedirect(route('workspaces.events.index', $workspace));
    }
}
