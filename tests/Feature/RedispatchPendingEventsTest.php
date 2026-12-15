<?php

namespace Tests\Feature;

use App\Jobs\DeliverWebhookJob;
use App\Models\DeliveryAttempt;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RedispatchPendingEventsTest extends TestCase
{
    use RefreshDatabase;

    private Source $source;
    private Destination $destination;

    protected function setUp(): void
    {
        parent::setUp();

        \Illuminate\Support\Facades\Queue::fake();

        $owner = User::factory()->create();
        $workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $owner->id]);
        $this->source = Source::create(['workspace_id' => $workspace->id, 'name' => 'Stripe']);
        $this->destination = Destination::create([
            'source_id'  => $this->source->id,
            'name'       => 'Billing',
            'target_url' => 'https://8.8.8.8/hook',
        ]);
    }

    private function eventReceived(string $when, array $overrides = [], ?Source $source = null): Event
    {
        return Event::create(array_merge([
            'source_id'   => ($source ?? $this->source)->id,
            'headers'     => [],
            'payload'     => ['a' => 1],
            'raw_body'    => '{"a":1}',
            'received_at' => now()->modify($when),
        ], $overrides));
    }

    private function sweep(): void
    {
        $this->artisan('events:redispatch-pending')->assertSuccessful();
    }

    public function test_a_stuck_pending_event_is_queued_again()
    {
        $event = $this->eventReceived('-5 minutes');

        $this->sweep();

        \Illuminate\Support\Facades\Queue::assertPushed(DeliverWebhookJob::class, 1);
        \Illuminate\Support\Facades\Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) =>
            $job->eventId === $event->id && $job->destinationId === $this->destination->id
        );
    }

    public function test_recent_events_are_left_alone()
    {
        $this->eventReceived('-30 seconds');

        $this->sweep();

        \Illuminate\Support\Facades\Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_events_older_than_a_day_are_not_swept_forever()
    {
        $this->eventReceived('-25 hours');

        $this->sweep();

        \Illuminate\Support\Facades\Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_sources_without_destinations_are_skipped()
    {
        $empty = Source::create(['workspace_id' => $this->source->workspace_id, 'name' => 'No destinations']);
        $this->eventReceived('-5 minutes', [], $empty);

        $this->sweep();

        \Illuminate\Support\Facades\Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_deleted_destinations_do_not_count()
    {
        $this->destination->delete();
        $this->eventReceived('-5 minutes');

        $this->sweep();

        \Illuminate\Support\Facades\Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_events_that_were_already_attempted_are_skipped()
    {
        $event = $this->eventReceived('-5 minutes');
        DeliveryAttempt::create([
            'event_id'             => $event->id,
            'destination_id'       => $this->destination->id,
            'attempt_number'       => 1,
            'response_status_code' => 500,
            'latency_ms'           => 5,
        ]);

        $this->sweep();

        \Illuminate\Support\Facades\Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_events_that_are_not_pending_are_skipped()
    {
        foreach (['delivered', 'retrying', 'failed'] as $status) {
            $this->eventReceived('-5 minutes', ['status' => $status]);
        }

        $this->sweep();

        \Illuminate\Support\Facades\Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_an_event_is_not_queued_twice_by_consecutive_sweeps()
    {
        $this->eventReceived('-5 minutes');

        $this->sweep();
        $this->sweep();

        \Illuminate\Support\Facades\Queue::assertPushed(DeliverWebhookJob::class, 1);
    }
}
