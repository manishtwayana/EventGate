<?php

namespace Tests\Feature;

use App\Models\DeliveryAttempt;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EventInspectorTest extends TestCase
{
    use RefreshDatabase;

    private function workspaceFor(User $user, string $name = 'Production'): Workspace
    {
        return Workspace::create([
            'name'     => $name,
            'slug'     => Str::slug($name) . '-' . Str::random(6),
            'owner_id' => $user->id,
        ]);
    }

    private function sourceIn(Workspace $workspace, string $name = 'Stripe'): Source
    {
        return Source::create(['workspace_id' => $workspace->id, 'name' => $name]);
    }

    private function eventFor(Source $source, array $overrides = []): Event
    {
        return Event::create(array_merge([
            'source_id' => $source->id,
            'headers'   => ['content-type' => ['application/json']],
            'payload'   => ['type' => 'invoice.paid'],
            'raw_body'  => '{"type":"invoice.paid"}',
        ], $overrides));
    }

    public function test_guests_are_redirected_to_the_login_page()
    {
        $this->get('/workspaces/1/events')->assertRedirect(route('login'));
    }

    public function test_members_see_their_events_newest_first()
    {
        $user = User::factory()->create();
        $workspace = $this->workspaceFor($user);
        $source = $this->sourceIn($workspace);

        $this->eventFor($source, ['payload' => ['type' => 'first']]);
        $this->eventFor($source, ['payload' => ['type' => 'second']]);

        $this->actingAs($user)
            ->get(route('workspaces.events.index', $workspace))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('events/index')
                ->where('workspace.id', $workspace->id)
                ->has('events', 2)
                ->where('events.0.type', 'second')
                ->where('events.1.type', 'first')
            );
    }

    public function test_events_from_other_workspaces_are_not_listed()
    {
        $user = User::factory()->create();
        $mine = $this->workspaceFor($user);
        $this->eventFor($this->sourceIn($mine));

        $someoneElse = User::factory()->create();
        $theirs = $this->workspaceFor($someoneElse, 'Theirs');
        $this->eventFor($this->sourceIn($theirs, 'Other source'));

        $this->actingAs($user)
            ->get(route('workspaces.events.index', $mine))
            ->assertInertia(fn (Assert $page) => $page->has('events', 1));
    }

    public function test_non_members_get_a_404_for_the_workspace()
    {
        $owner = User::factory()->create();
        $workspace = $this->workspaceFor($owner);

        $this->actingAs(User::factory()->create())
            ->get(route('workspaces.events.index', $workspace))
            ->assertNotFound();
    }

    public function test_events_can_be_filtered_by_status()
    {
        $user = User::factory()->create();
        $workspace = $this->workspaceFor($user);
        $source = $this->sourceIn($workspace);

        $this->eventFor($source, ['status' => 'failed']);
        $this->eventFor($source, ['status' => 'pending']);
        $this->eventFor($source, ['status' => 'pending']);

        $this->actingAs($user)
            ->get(route('workspaces.events.index', $workspace) . '?status=failed')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.status', 'failed')
                ->where('filters.status', 'failed')
            );
    }

    public function test_events_can_be_filtered_by_source()
    {
        $user = User::factory()->create();
        $workspace = $this->workspaceFor($user);
        $stripe = $this->sourceIn($workspace, 'Stripe');
        $github = $this->sourceIn($workspace, 'GitHub');

        $this->eventFor($stripe);
        $this->eventFor($github);
        $this->eventFor($github);

        $this->actingAs($user)
            ->get(route('workspaces.events.index', $workspace) . '?source=' . $github->id)
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 2)
                ->where('events.0.source_name', 'GitHub')
            );
    }

    public function test_an_unknown_status_filter_is_rejected()
    {
        $user = User::factory()->create();
        $workspace = $this->workspaceFor($user);

        $this->actingAs($user)
            ->get(route('workspaces.events.index', $workspace) . '?status=bogus')
            ->assertSessionHasErrors('status');
    }

    public function test_the_event_detail_shows_payload_and_delivery_attempts()
    {
        $user = User::factory()->create();
        $workspace = $this->workspaceFor($user);
        $source = $this->sourceIn($workspace);
        $event = $this->eventFor($source);

        $destination = Destination::create([
            'source_id'  => $source->id,
            'name'       => 'Billing',
            'target_url' => 'https://example.com/hook?token=secret',
        ]);

        DeliveryAttempt::create([
            'event_id'             => $event->id,
            'destination_id'       => $destination->id,
            'attempt_number'       => 1,
            'response_status_code' => 200,
            'response_body'        => 'ok',
            'latency_ms'           => 12,
        ]);

        $this->actingAs($user)
            ->get(route('workspaces.events.show', [$workspace, $event]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('events/show')
                ->where('event.id', $event->id)
                ->where('event.type', 'invoice.paid')
                ->where('event.payload.type', 'invoice.paid')
                ->has('event.attempts', 1)
                ->where('event.attempts.0.status_code', 200)
                ->where('event.attempts.0.destination_name', 'Billing')
                // the query string (which can hold a token) is never sent to the browser
                ->where('event.attempts.0.destination_url', 'https://example.com/hook')
            );
    }

    public function test_an_event_from_another_workspace_returns_404()
    {
        $user = User::factory()->create();
        $mine = $this->workspaceFor($user);

        $someoneElse = User::factory()->create();
        $theirs = $this->workspaceFor($someoneElse, 'Theirs');
        $foreignEvent = $this->eventFor($this->sourceIn($theirs));

        $this->actingAs($user)
            ->get(route('workspaces.events.show', [$mine, $foreignEvent]))
            ->assertNotFound();
    }

    public function test_non_members_cannot_open_an_event()
    {
        $owner = User::factory()->create();
        $workspace = $this->workspaceFor($owner);
        $event = $this->eventFor($this->sourceIn($workspace));

        $this->actingAs(User::factory()->create())
            ->get(route('workspaces.events.show', [$workspace, $event]))
            ->assertNotFound();
    }
}
