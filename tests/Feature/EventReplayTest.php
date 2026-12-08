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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class EventReplayTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Workspace $workspace;
    private Source $source;
    private Destination $billing;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->user = User::factory()->create();
        $this->workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $this->user->id]);
        $this->source = Source::create(['workspace_id' => $this->workspace->id, 'name' => 'Stripe']);
        $this->billing = Destination::create([
            'source_id'  => $this->source->id,
            'name'       => 'Billing',
            'target_url' => 'https://8.8.8.8/hook',
        ]);

        $this->event = Event::create([
            'source_id' => $this->source->id,
            'headers'   => ['content-type' => ['application/json']],
            'payload'   => ['type' => 'invoice.paid'],
            'raw_body'  => '{"type":"invoice.paid"}',
            'status'    => 'failed',
        ]);
    }

    private function attempt(Destination $destination, int $number, ?int $status): void
    {
        DeliveryAttempt::create([
            'event_id'             => $this->event->id,
            'destination_id'       => $destination->id,
            'attempt_number'       => $number,
            'response_status_code' => $status,
            'latency_ms'           => 5,
        ]);
    }

    private function replay(?User $as = null, ?Event $event = null)
    {
        return $this->actingAs($as ?? $this->user)
            ->post(route('workspaces.events.replay', [$this->workspace, $event ?? $this->event]));
    }

    public function test_a_failed_event_is_queued_again_and_marked_retrying()
    {
        $this->attempt($this->billing, 1, 500);

        $this->replay()->assertRedirect(route('workspaces.events.show', [$this->workspace, $this->event]));

        $this->assertSame(EventStatus::Retrying, $this->event->fresh()->status);
        Queue::assertPushed(DeliverWebhookJob::class, 1);
        Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) =>
            $job->eventId === $this->event->id
            && $job->destinationId === $this->billing->id
            && $job->attempt === 1
        );
    }

    public function test_numbering_continues_after_the_earlier_attempts()
    {
        foreach ([1, 2, 3] as $number) {
            $this->attempt($this->billing, $number, 500);
        }

        $this->replay();

        Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => $job->offset === 3);
    }

    public function test_destinations_that_already_succeeded_are_skipped()
    {
        $analytics = Destination::create([
            'source_id'  => $this->source->id,
            'name'       => 'Analytics',
            'target_url' => 'https://1.1.1.1/hook',
        ]);

        $this->attempt($this->billing, 1, 500);
        $this->attempt($analytics, 1, 200);

        $this->replay();

        Queue::assertPushed(DeliverWebhookJob::class, 1);
        Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) =>
            $job->destinationId === $this->billing->id
        );
    }

    public function test_only_failed_events_can_be_replayed()
    {
        $this->event->update(['status' => 'delivered']);

        $this->replay()->assertSessionHasErrors('replay');

        Queue::assertNotPushed(DeliverWebhookJob::class);
        $this->assertSame(EventStatus::Delivered, $this->event->fresh()->status);
    }

    public function test_a_second_replay_is_refused_while_the_first_is_running()
    {
        $this->replay();
        $this->replay()->assertSessionHasErrors('replay');

        Queue::assertPushed(DeliverWebhookJob::class, 1);
    }

    public function test_replay_needs_a_destination_that_is_left()
    {
        $this->attempt($this->billing, 1, 200);   // already delivered everywhere

        $this->replay()->assertSessionHasErrors('replay');

        Queue::assertNotPushed(DeliverWebhookJob::class);
        $this->assertSame(EventStatus::Failed, $this->event->fresh()->status);
    }

    public function test_non_members_cannot_replay()
    {
        $this->replay(User::factory()->create())->assertNotFound();

        Queue::assertNotPushed(DeliverWebhookJob::class);
        $this->assertSame(EventStatus::Failed, $this->event->fresh()->status);
    }

    public function test_an_event_from_another_workspace_cannot_be_replayed()
    {
        $other = User::factory()->create();
        $otherWorkspace = Workspace::create(['name' => 'Other', 'slug' => 'other', 'owner_id' => $other->id]);
        $otherSource = Source::create(['workspace_id' => $otherWorkspace->id, 'name' => 'Theirs']);
        Destination::create(['source_id' => $otherSource->id, 'name' => 'Hook', 'target_url' => 'https://8.8.8.8/x']);
        $foreign = Event::create([
            'source_id' => $otherSource->id,
            'headers'   => [],
            'payload'   => ['a' => 1],
            'raw_body'  => '{"a":1}',
            'status'    => 'failed',
        ]);

        // my workspace in the URL, someone else's event ID
        $this->replay($this->user, $foreign)->assertNotFound();

        Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_guests_cannot_replay()
    {
        $this->post(route('workspaces.events.replay', [$this->workspace, $this->event]))
            ->assertRedirect(route('login'));
    }

    public function test_replayed_deliveries_continue_the_attempt_numbering_in_the_log_and_header()
    {
        Http::fake(['8.8.8.8/*' => Http::response('ok', 200)]);

        (new DeliverWebhookJob($this->event->id, $this->billing->id, 1, 3))->handle();

        $this->assertDatabaseHas('delivery_attempts', [
            'event_id'       => $this->event->id,
            'attempt_number' => 4,
        ]);
        Http::assertSent(fn (Request $request) => $request->hasHeader('X-Gateway-Attempt', '4'));
    }
}
