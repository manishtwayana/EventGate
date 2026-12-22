<?php

namespace Tests\Feature;

use App\Jobs\DeliverWebhookJob;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RolePermissionsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $admin;
    private User $member;
    private Workspace $workspace;
    private Source $source;
    private Destination $destination;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();

        $this->workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $this->owner->id]);
        $this->workspace->members()->attach($this->admin->id, ['role' => 'admin']);
        $this->workspace->members()->attach($this->member->id, ['role' => 'member']);

        $this->source = Source::create(['workspace_id' => $this->workspace->id, 'name' => 'Stripe']);
        $this->destination = Destination::create([
            'source_id'  => $this->source->id,
            'name'       => 'Billing',
            'target_url' => 'https://8.8.8.8/hook',
        ]);
    }

    private function sourceData(): array
    {
        return ['name' => 'New source', 'signature_header' => null, 'signing_secret' => null, 'is_active' => true];
    }

    private function destinationData(): array
    {
        return ['name' => 'New destination', 'target_url' => 'https://8.8.8.8/other', 'max_retries' => 5, 'rate_limit_per_minute' => null, 'headers' => []];
    }

    public function test_members_cannot_change_sources()
    {
        $as = $this->actingAs($this->member);

        $as->get(route('workspaces.sources.create', $this->workspace))->assertForbidden();
        $as->post(route('workspaces.sources.store', $this->workspace), $this->sourceData())->assertForbidden();
        $as->put(route('workspaces.sources.update', [$this->workspace, $this->source]), $this->sourceData())->assertForbidden();
        $as->delete(route('workspaces.sources.destroy', [$this->workspace, $this->source]), ['confirm' => 'Stripe'])->assertForbidden();

        $this->assertSame(1, Source::count());
        $this->assertSame('Stripe', $this->source->fresh()->name);
    }

    public function test_members_cannot_change_destinations()
    {
        $as = $this->actingAs($this->member);

        $as->post(route('workspaces.destinations.store', [$this->workspace, $this->source]), $this->destinationData())->assertForbidden();
        $as->put(route('workspaces.destinations.update', [$this->workspace, $this->source, $this->destination]), $this->destinationData())->assertForbidden();
        $as->delete(route('workspaces.destinations.destroy', [$this->workspace, $this->source, $this->destination]))->assertForbidden();

        $this->assertSame(1, Destination::count());
        $this->assertSame('Billing', $this->destination->fresh()->name);
    }

    public function test_members_can_look_at_sources_but_the_page_knows_they_cannot_edit()
    {
        $this->actingAs($this->member)
            ->get(route('workspaces.sources.index', $this->workspace))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can_manage', false)->has('sources', 1));

        $this->actingAs($this->member)
            ->get(route('workspaces.sources.show', [$this->workspace, $this->source]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('can_manage', false)
                ->missing('source.signing_secret')
                ->has('destinations', 1)
            );
    }

    public function test_members_can_view_search_and_replay_events()
    {
        Queue::fake();
        $event = Event::create([
            'source_id' => $this->source->id,
            'headers'   => [],
            'payload'   => ['type' => 'invoice.paid'],
            'raw_body'  => '{"type":"invoice.paid"}',
            'status'    => 'failed',
        ]);

        $this->actingAs($this->member)->get(route('workspaces.events.index', $this->workspace))->assertOk();
        $this->actingAs($this->member)->get(route('workspaces.events.index', $this->workspace) . '?q=type%3Dinvoice.paid')->assertOk();
        $this->actingAs($this->member)->get(route('workspaces.events.show', [$this->workspace, $event]))->assertOk();

        $this->actingAs($this->member)
            ->post(route('workspaces.events.replay', [$this->workspace, $event]))
            ->assertRedirect();

        Queue::assertPushed(DeliverWebhookJob::class, 1);
    }

    public function test_admins_can_manage_sources_and_destinations()
    {
        $as = $this->actingAs($this->admin);

        $as->get(route('workspaces.sources.create', $this->workspace))->assertOk();
        $as->post(route('workspaces.sources.store', $this->workspace), $this->sourceData())->assertRedirect();
        $as->post(route('workspaces.destinations.store', [$this->workspace, $this->source]), $this->destinationData())->assertRedirect();
        $as->put(route('workspaces.destinations.update', [$this->workspace, $this->source, $this->destination]), $this->destinationData())->assertRedirect();

        $this->assertSame(2, Source::count());
        $this->assertSame(2, Destination::count());

        $as->get(route('workspaces.sources.index', $this->workspace))
            ->assertInertia(fn (Assert $page) => $page->where('can_manage', true));
    }

    public function test_owners_can_manage_sources()
    {
        $this->actingAs($this->owner)
            ->get(route('workspaces.sources.show', [$this->workspace, $this->source]))
            ->assertInertia(fn (Assert $page) => $page->where('can_manage', true));
    }

    public function test_a_demoted_admin_loses_the_right_to_edit_immediately()
    {
        $this->actingAs($this->admin)
            ->post(route('workspaces.sources.store', $this->workspace), $this->sourceData())
            ->assertRedirect();

        $this->workspace->members()->updateExistingPivot($this->admin->id, ['role' => 'member']);

        $this->actingAs($this->admin)
            ->post(route('workspaces.sources.store', $this->workspace), $this->sourceData())
            ->assertForbidden();
    }

    public function test_the_same_person_can_have_different_roles_in_different_workspaces()
    {
        $other = Workspace::create(['name' => 'Their own', 'slug' => 'their-own', 'owner_id' => $this->member->id]);

        $this->actingAs($this->member)
            ->post(route('workspaces.sources.store', $other), $this->sourceData())
            ->assertRedirect();   // owner there

        $this->actingAs($this->member)
            ->post(route('workspaces.sources.store', $this->workspace), $this->sourceData())
            ->assertForbidden();  // plain member here
    }
}
