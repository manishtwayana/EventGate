<?php

namespace Tests\Feature;

use App\Enums\EventStatus;
use App\Jobs\DeliverWebhookJob;
use App\Models\DeliveryAttempt;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DestinationManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Workspace $workspace;
    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $this->user->id]);
        $this->source = Source::create(['workspace_id' => $this->workspace->id, 'name' => 'Stripe']);
    }

    private function validData(array $overrides = []): array
    {
        return array_merge([
            'name'                  => 'Billing',
            'target_url'            => 'https://8.8.8.8/hook',
            'max_retries'           => 5,
            'rate_limit_per_minute' => null,
            'headers'               => [],
        ], $overrides);
    }

    private function makeDestination(array $overrides = []): Destination
    {
        return Destination::create(array_merge([
            'source_id'  => $this->source->id,
            'name'       => 'Billing',
            'target_url' => 'https://8.8.8.8/hook',
        ], $overrides));
    }

    private function store(array $data = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user)
            ->post(route('workspaces.destinations.store', [$this->workspace, $this->source]), $this->validData($data));
    }

    private function update(Destination $destination, array $data = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user)
            ->put(route('workspaces.destinations.update', [$this->workspace, $this->source, $destination]), $this->validData($data));
    }

    public function test_a_destination_can_be_created_with_custom_headers()
    {
        $this->store([
            'rate_limit_per_minute' => 60,
            'headers'               => [['name' => 'X-Api-Key', 'value' => 'abc123']],
        ])->assertRedirect(route('workspaces.sources.show', [$this->workspace, $this->source]));

        $destination = Destination::sole();
        $this->assertSame($this->source->id, $destination->source_id);
        $this->assertSame(60, $destination->rate_limit_per_minute);
        $this->assertSame(['X-Api-Key' => 'abc123'], $destination->custom_headers);
    }

    public function test_new_headers_need_a_value()
    {
        $this->store(['headers' => [['name' => 'X-Api-Key', 'value' => null]]])
            ->assertSessionHasErrors('headers.0.value');

        $this->assertSame(0, Destination::count());
    }

    public function test_private_and_local_targets_are_refused()
    {
        foreach (['http://10.0.0.5/hook', 'http://127.0.0.1/x', 'http://localhost/x', 'http://192.168.1.10/x'] as $url) {
            $this->store(['target_url' => $url])->assertSessionHasErrors('target_url');
        }

        $this->assertSame(0, Destination::count());
    }

    public function test_only_http_and_https_urls_are_accepted()
    {
        foreach (['ftp://8.8.8.8/x', 'not a url', 'javascript:alert(1)', 'file:///etc/passwd'] as $url) {
            $this->store(['target_url' => $url])->assertSessionHasErrors('target_url');
        }
    }

    public function test_headers_set_by_the_gateway_cannot_be_overridden()
    {
        foreach (['Host', 'content-length', 'Transfer-Encoding', 'X-Gateway-Event-Id'] as $name) {
            $this->store(['headers' => [['name' => $name, 'value' => 'x']]])
                ->assertSessionHasErrors('headers.0.name');
        }
    }

    public function test_header_names_and_values_are_checked_for_injection()
    {
        $this->store(['headers' => [['name' => 'Bad Header', 'value' => 'x']]])->assertSessionHasErrors('headers.0.name');
        $this->store(['headers' => [['name' => 'X-Ok', 'value' => "a\r\nX-Evil: 1"]]])->assertSessionHasErrors('headers.0.value');

        $this->assertSame(0, Destination::count());
    }

    public function test_duplicate_header_names_are_refused_regardless_of_case()
    {
        $this->store(['headers' => [
            ['name' => 'X-Api-Key', 'value' => 'a'],
            ['name' => 'x-api-key', 'value' => 'b'],
        ]])->assertSessionHasErrors('headers');
    }

    public function test_limits_are_enforced()
    {
        $this->store(['max_retries' => 11])->assertSessionHasErrors('max_retries');
        $this->store(['max_retries' => -1])->assertSessionHasErrors('max_retries');
        $this->store(['rate_limit_per_minute' => 0])->assertSessionHasErrors('rate_limit_per_minute');
        $this->store(['rate_limit_per_minute' => 100001])->assertSessionHasErrors('rate_limit_per_minute');
        $this->store(['name' => ''])->assertSessionHasErrors('name');

        $tooMany = array_map(fn ($i) => ['name' => "X-H-{$i}", 'value' => 'v'], range(1, 21));
        $this->store(['headers' => $tooMany])->assertSessionHasErrors('headers');
    }

    public function test_updating_keeps_blank_header_values_replaces_given_ones_and_drops_removed_rows()
    {
        $destination = $this->makeDestination([
            'custom_headers' => ['X-A' => 'one', 'X-B' => 'two', 'X-C' => 'three'],
        ]);

        $this->update($destination, [
            'name'    => 'Renamed',
            'headers' => [
                ['name' => 'X-A', 'value' => ''],        // blank: keep "one"
                ['name' => 'X-B', 'value' => 'changed'], // replaced
                // X-C is not submitted: removed
            ],
        ])->assertRedirect();

        $destination->refresh();
        $this->assertSame('Renamed', $destination->name);
        $this->assertSame(['X-A' => 'one', 'X-B' => 'changed'], $destination->custom_headers);
    }

    public function test_a_new_header_added_while_editing_needs_a_value()
    {
        $destination = $this->makeDestination(['custom_headers' => ['X-A' => 'one']]);

        $this->update($destination, ['headers' => [
            ['name' => 'X-A', 'value' => ''],
            ['name' => 'X-New', 'value' => ''],
        ]])->assertSessionHasErrors('headers.1.value');

        $this->assertSame(['X-A' => 'one'], $destination->fresh()->custom_headers);
    }

    public function test_deleting_a_destination_keeps_its_delivery_history()
    {
        $destination = $this->makeDestination();
        $event = Event::create(['source_id' => $this->source->id, 'headers' => [], 'payload' => ['a' => 1], 'raw_body' => '{"a":1}']);
        DeliveryAttempt::create([
            'event_id'             => $event->id,
            'destination_id'       => $destination->id,
            'attempt_number'       => 1,
            'response_status_code' => 200,
            'latency_ms'           => 5,
        ]);

        $this->actingAs($this->user)
            ->delete(route('workspaces.destinations.destroy', [$this->workspace, $this->source, $destination]))
            ->assertRedirect();

        $this->assertSame(0, Destination::count());
        $this->assertSame(1, Destination::withTrashed()->count());
        $this->assertSame(1, DeliveryAttempt::count());

        // the timeline still names the deleted destination
        $this->actingAs($this->user)
            ->get(route('workspaces.events.show', [$this->workspace, $event]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('event.attempts.0.destination_name', 'Billing')
            );
    }

    public function test_the_source_page_lists_only_live_destinations()
    {
        $this->makeDestination(['name' => 'Kept']);
        $this->makeDestination(['name' => 'Gone'])->delete();

        $this->actingAs($this->user)
            ->get(route('workspaces.sources.show', [$this->workspace, $this->source]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('destinations', 1)
                ->where('destinations.0.name', 'Kept')
            );
    }

    public function test_queued_deliveries_to_a_deleted_destination_are_dropped_quietly()
    {
        Queue::fake();
        Http::fake();

        $destination = $this->makeDestination();
        $event = Event::create(['source_id' => $this->source->id, 'headers' => [], 'payload' => ['a' => 1], 'raw_body' => '{"a":1}']);
        $destination->delete();

        (new DeliverWebhookJob($event->id, $destination->id))->handle();

        Http::assertNothingSent();
        $this->assertSame(0, DeliveryAttempt::count());
    }

    public function test_deleted_destinations_do_not_count_towards_an_events_delivery_status()
    {
        $live = $this->makeDestination(['name' => 'Live']);
        $removed = $this->makeDestination(['name' => 'Removed', 'target_url' => 'https://1.1.1.1/hook']);
        $event = Event::create(['source_id' => $this->source->id, 'headers' => [], 'payload' => ['a' => 1], 'raw_body' => '{"a":1}']);

        // the removed destination had succeeded before it was deleted
        DeliveryAttempt::create(['event_id' => $event->id, 'destination_id' => $removed->id, 'attempt_number' => 1, 'response_status_code' => 200, 'latency_ms' => 5]);
        $removed->delete();

        $event->refreshStatus();
        $this->assertSame(EventStatus::Pending, $event->fresh()->status);   // the live one has not answered yet

        DeliveryAttempt::create(['event_id' => $event->id, 'destination_id' => $live->id, 'attempt_number' => 1, 'response_status_code' => 200, 'latency_ms' => 5]);
        $event->refreshStatus();
        $this->assertSame(EventStatus::Delivered, $event->fresh()->status);
    }

    public function test_new_destinations_are_used_by_the_ingest_endpoint_right_away()
    {
        Queue::fake();
        $url = '/api/v1/ingest/' . $this->source->id;

        $this->postJson($url, ['n' => 1])->assertStatus(202);
        Queue::assertNotPushed(DeliverWebhookJob::class);   // no destinations yet; the source is now cached

        $this->makeDestination();

        $this->postJson($url, ['n' => 2])->assertStatus(202);
        Queue::assertPushed(DeliverWebhookJob::class, 1);
    }

    public function test_changing_a_destination_through_the_ui_clears_the_ingest_cache()
    {
        Cache::put("source:{$this->source->id}", ['stale' => true], 60);

        $this->store()->assertRedirect();

        $this->assertFalse(Cache::has("source:{$this->source->id}"));
    }

    public function test_non_members_cannot_manage_destinations()
    {
        $destination = $this->makeDestination();
        $stranger = User::factory()->create();

        $this->store([], $stranger)->assertNotFound();
        $this->update($destination, [], $stranger)->assertNotFound();
        $this->actingAs($stranger)
            ->delete(route('workspaces.destinations.destroy', [$this->workspace, $this->source, $destination]))
            ->assertNotFound();

        $this->assertSame(1, Destination::count());
        $this->assertSame('Billing', $destination->fresh()->name);
    }

    public function test_a_destination_of_another_source_cannot_be_edited_through_this_one()
    {
        $otherSource = Source::create(['workspace_id' => $this->workspace->id, 'name' => 'GitHub']);
        $foreign = Destination::create(['source_id' => $otherSource->id, 'name' => 'Theirs', 'target_url' => 'https://8.8.8.8/x']);

        $this->update($foreign, ['name' => 'Hijacked'])->assertNotFound();
        $this->actingAs($this->user)
            ->delete(route('workspaces.destinations.destroy', [$this->workspace, $this->source, $foreign]))
            ->assertNotFound();

        $this->assertSame('Theirs', $foreign->fresh()->name);
    }

    public function test_a_source_of_another_workspace_cannot_receive_destinations()
    {
        $other = User::factory()->create();
        $otherWorkspace = Workspace::create(['name' => 'Other', 'slug' => 'other', 'owner_id' => $other->id]);
        $foreignSource = Source::create(['workspace_id' => $otherWorkspace->id, 'name' => 'Theirs']);

        $this->actingAs($this->user)
            ->post(route('workspaces.destinations.store', [$this->workspace, $foreignSource]), $this->validData())
            ->assertNotFound();

        $this->assertSame(0, Destination::count());
    }

    public function test_a_malformed_destination_id_is_a_404()
    {
        $this->actingAs($this->user)
            ->put("/workspaces/{$this->workspace->id}/sources/{$this->source->id}/destinations/nope", $this->validData())
            ->assertNotFound();

        $this->actingAs($this->user)
            ->put(route('workspaces.destinations.update', [$this->workspace, $this->source, (string) Str::uuid()]), $this->validData())
            ->assertNotFound();
    }
}
