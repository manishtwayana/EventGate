<?php

namespace Tests\Feature;

use App\Events\EventReceived;
use App\Events\EventStatusChanged;
use App\Models\DeliveryAttempt;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BroadcastPayloadTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $this->workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $owner->id]);
        $this->source = Source::create(['workspace_id' => $this->workspace->id, 'name' => 'Stripe']);
    }

    private function makeEvent(array $payload = ['type' => 'invoice.paid']): Event
    {
        return Event::create([
            'source_id' => $this->source->id,
            'headers'   => ['authorization' => ['Bearer x']],
            'payload'   => $payload,
            'raw_body'  => json_encode($payload),
        ])->fresh();
    }

    public function test_event_received_goes_to_the_workspace_channel_on_the_broadcasts_queue()
    {
        $broadcast = new EventReceived($this->makeEvent());

        $this->assertSame('private-workspace.' . $this->workspace->id, $broadcast->broadcastOn()[0]->name);
        $this->assertSame('event.received', $broadcast->broadcastAs());
        $this->assertSame('broadcasts', $broadcast->broadcastQueue());
    }

    public function test_event_received_carries_metadata_only()
    {
        $data = (new EventReceived($this->makeEvent(['type' => 'invoice.paid', 'card' => '4242'])))->broadcastWith();

        $this->assertSame('invoice.paid', $data['type']);
        $this->assertSame('Stripe', $data['source_name']);
        $this->assertSame('pending', $data['status']);
        $this->assertNotNull($data['received_at']);

        // Reverb limits message size, and payloads can hold sensitive data
        foreach (['payload', 'headers', 'raw_body'] as $key) {
            $this->assertArrayNotHasKey($key, $data);
        }
    }

    public function test_the_event_type_falls_back_to_event_then_action()
    {
        $this->assertSame('push', $this->makeEvent(['event' => 'push'])->type());
        $this->assertSame('opened', $this->makeEvent(['action' => 'opened'])->type());
        $this->assertNull($this->makeEvent(['foo' => 'bar'])->type());
    }

    public function test_status_changed_reports_the_status_and_attempt_count()
    {
        $event = $this->makeEvent();
        $destination = Destination::create([
            'source_id'  => $this->source->id,
            'name'       => 'Billing',
            'target_url' => 'https://8.8.8.8/hook',
        ]);

        foreach ([1, 2] as $number) {
            DeliveryAttempt::create([
                'event_id'             => $event->id,
                'destination_id'       => $destination->id,
                'attempt_number'       => $number,
                'response_status_code' => 500,
                'latency_ms'           => 10,
            ]);
        }
        $event->update(['status' => 'retrying']);

        $broadcast = new EventStatusChanged($event->fresh());

        $this->assertSame('private-workspace.' . $this->workspace->id, $broadcast->broadcastOn()[0]->name);
        $this->assertSame('event.status-changed', $broadcast->broadcastAs());
        $this->assertSame(
            ['id' => $event->id, 'status' => 'retrying', 'attempts' => 2],
            $broadcast->broadcastWith(),
        );
    }
}
