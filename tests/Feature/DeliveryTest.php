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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    use RefreshDatabase;

    private Source $source;
    private Destination $destination;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        // Retries and broadcasts are captured instead of executed.
        Queue::fake();

        $owner = User::factory()->create();
        $workspace = Workspace::create(['name' => 'Test', 'slug' => 'test', 'owner_id' => $owner->id]);

        $this->source = Source::create(['workspace_id' => $workspace->id, 'name' => 'Stripe']);

        // Public IP literals keep the SSRF guard from needing DNS in tests.
        $this->destination = Destination::create([
            'source_id'      => $this->source->id,
            'name'           => 'Billing',
            'target_url'     => 'https://8.8.8.8/hook',
            'custom_headers' => ['X-Test' => 'abc'],
            'max_retries'    => 2,
        ]);

        $this->event = Event::create([
            'source_id' => $this->source->id,
            'headers'   => ['content-type' => ['application/json']],
            'payload'   => ['type' => 'invoice.paid'],
            'raw_body'  => '{"type":"invoice.paid"}',
        ]);
    }

    private function deliver(int $attempt = 1, ?Destination $destination = null): void
    {
        $destination ??= $this->destination;

        (new DeliverWebhookJob($this->event->id, $destination->id, $attempt))->handle();
    }

    private function eventStatus(): EventStatus
    {
        return $this->event->fresh()->status;
    }

    public function test_successful_delivery_marks_the_event_delivered(): void
    {
        Http::fake(['8.8.8.8/*' => Http::response('ok', 200)]);

        $this->deliver();

        $this->assertDatabaseHas('delivery_attempts', [
            'event_id'             => $this->event->id,
            'destination_id'       => $this->destination->id,
            'attempt_number'       => 1,
            'response_status_code' => 200,
        ]);
        $this->assertSame(EventStatus::Delivered, $this->eventStatus());
        Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_the_original_body_and_gateway_headers_are_forwarded(): void
    {
        Http::fake(['8.8.8.8/*' => Http::response('ok', 200)]);

        $this->deliver();

        Http::assertSent(fn (Request $request) =>
            $request->body() === $this->event->raw_body
            && $request->hasHeader('X-Gateway-Event-Id', $this->event->id)
            && $request->hasHeader('X-Gateway-Attempt', '1')
            && $request->hasHeader('X-Test', 'abc')
        );
    }

    public function test_server_error_schedules_a_retry(): void
    {
        Http::fake(['8.8.8.8/*' => Http::response('boom', 500)]);

        $this->deliver();

        $this->assertDatabaseHas('delivery_attempts', ['attempt_number' => 1, 'response_status_code' => 500]);
        $this->assertSame(EventStatus::Retrying, $this->eventStatus());
        Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) =>
            $job->attempt === 2 && $job->eventId === $this->event->id
        );
    }

    public function test_rate_limited_response_is_retried(): void
    {
        Http::fake(['8.8.8.8/*' => Http::response('slow down', 429)]);

        $this->deliver();

        $this->assertSame(EventStatus::Retrying, $this->eventStatus());
        Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => $job->attempt === 2);
    }

    public function test_connection_errors_are_logged_and_retried(): void
    {
        Http::fake(['8.8.8.8/*' => fn () => throw new ConnectionException('Connection timed out')]);

        $this->deliver();

        $attempt = DeliveryAttempt::sole();
        $this->assertNull($attempt->response_status_code);
        $this->assertStringContainsString('timed out', $attempt->error_message);
        $this->assertSame(EventStatus::Retrying, $this->eventStatus());
        Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => $job->attempt === 2);
    }

    public function test_permanent_client_error_fails_without_retrying(): void
    {
        Http::fake(['8.8.8.8/*' => Http::response('bad request', 400)]);

        $this->deliver();

        $this->assertSame(EventStatus::Failed, $this->eventStatus());
        Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_event_fails_once_retries_are_exhausted(): void
    {
        Http::fake(['8.8.8.8/*' => Http::response('boom', 500)]);

        // max_retries is 2, so attempt 3 is the last one
        $this->deliver(attempt: 3);

        $this->assertSame(EventStatus::Failed, $this->eventStatus());
        Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_private_destinations_are_blocked_and_not_retried(): void
    {
        Http::fake();
        $this->destination->update(['target_url' => 'http://10.0.0.5/hook']);

        $this->deliver();

        Http::assertNothingSent();
        $attempt = DeliveryAttempt::sole();
        $this->assertNull($attempt->response_status_code);
        $this->assertStringContainsString('blocked', $attempt->error_message);
        $this->assertSame(EventStatus::Failed, $this->eventStatus());
        Queue::assertNotPushed(DeliverWebhookJob::class);
    }

    public function test_a_destination_that_already_succeeded_is_not_called_again(): void
    {
        Http::fake();

        DeliveryAttempt::create([
            'event_id'             => $this->event->id,
            'destination_id'       => $this->destination->id,
            'attempt_number'       => 1,
            'response_status_code' => 200,
            'latency_ms'           => 5,
        ]);

        $this->deliver();

        Http::assertNothingSent();
        $this->assertSame(1, DeliveryAttempt::count());
    }

    public function test_event_is_delivered_only_after_every_destination_succeeds(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $second = Destination::create([
            'source_id'  => $this->source->id,
            'name'       => 'Analytics',
            'target_url' => 'https://1.1.1.1/hook',
        ]);

        $this->deliver();
        $this->assertSame(EventStatus::Pending, $this->eventStatus());

        $this->deliver(destination: $second);
        $this->assertSame(EventStatus::Delivered, $this->eventStatus());
    }

    public function test_a_failed_destination_keeps_the_event_failed_even_if_another_succeeds(): void
    {
        Http::fake([
            '8.8.8.8/*' => Http::response('bad request', 400),
            '1.1.1.1/*' => Http::response('ok', 200),
        ]);

        $second = Destination::create([
            'source_id'  => $this->source->id,
            'name'       => 'Analytics',
            'target_url' => 'https://1.1.1.1/hook',
        ]);

        $this->deliver();
        $this->deliver(destination: $second);

        $this->assertSame(EventStatus::Failed, $this->eventStatus());
    }

    public function test_response_bodies_are_truncated_to_two_kilobytes(): void
    {
        Http::fake(['8.8.8.8/*' => Http::response(str_repeat('a', 5000), 200)]);

        $this->deliver();

        $this->assertSame(2048, strlen(DeliveryAttempt::sole()->response_body));
    }
}
