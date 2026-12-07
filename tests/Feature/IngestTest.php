<?php

namespace Tests\Feature;

use App\Jobs\DeliverWebhookJob;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class IngestTest extends TestCase
{
    use RefreshDatabase;

    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $owner = User::factory()->create();
        $workspace = Workspace::create(['name' => 'Test', 'slug' => 'test', 'owner_id' => $owner->id]);

        $this->source = Source::create([
            'workspace_id'     => $workspace->id,
            'name'             => 'Stripe',
            'signing_secret'   => 'topsecret',
            'signature_header' => 'X-Hub-Signature-256',
        ]);

        Destination::create([
            'source_id'  => $this->source->id,
            'name'       => 'Billing',
            'target_url' => 'https://8.8.8.8/hook',
        ]);
    }

    /** Post a raw body the way a provider would, signed unless $secret is null. */
    private function ingest(
        string $body,
        ?string $secret = 'topsecret',
        ?string $idempotencyKey = null,
        ?string $sourceId = null,
        string $contentType = 'application/json',
    ) {
        $headers = ['Content-Type' => $contentType];

        if ($secret !== null) {
            $headers['X-Hub-Signature-256'] = 'sha256=' . hash_hmac('sha256', $body, $secret);
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $this->call(
            'POST',
            '/api/v1/ingest/' . ($sourceId ?? $this->source->id),
            [], [], [],
            $this->transformHeadersToServerVars($headers),
            $body,
        );
    }

    public function test_valid_signed_webhook_is_accepted_and_stored(): void
    {
        $body = '{"type":"invoice.paid","id":"evt_1"}';

        $this->ingest($body)->assertStatus(202)->assertJsonStructure(['id']);

        $event = Event::sole();
        $this->assertSame($body, $event->raw_body);
        $this->assertSame('invoice.paid', $event->payload['type']);
        $this->assertSame('pending', $event->status->value);

        Queue::assertPushed(DeliverWebhookJob::class, 1);
    }

    public function test_repeated_requests_work_with_a_serializing_cache_store(): void
    {
        // The default test cache (array) keeps objects as they are and would hide
        // serialization problems. Production uses Redis, which serializes, so use it here.
        config(['cache.default' => 'redis']);
        Cache::forget("source:{$this->source->id}");

        $this->ingest('{"a":1}', 'topsecret', 'cache-' . Str::random(12))->assertStatus(202);
        // the second request is served from the cached source
        $this->ingest('{"a":2}', 'topsecret', 'cache-' . Str::random(12))->assertStatus(202);

        Cache::forget("source:{$this->source->id}");
        $this->assertSame(2, Event::count());
    }

    public function test_one_job_is_queued_per_destination(): void
    {
        Destination::create([
            'source_id'  => $this->source->id,
            'name'       => 'Analytics',
            'target_url' => 'https://1.1.1.1/hook',
        ]);

        $this->ingest('{"a":1}')->assertStatus(202);

        Queue::assertPushed(DeliverWebhookJob::class, 2);
    }

    public function test_invalid_signature_is_rejected(): void
    {
        $this->ingest('{"a":1}', 'wrong-secret')->assertStatus(401);

        $this->assertSame(0, Event::count());
        Queue::assertNothingPushed();
    }

    public function test_missing_signature_is_rejected_when_a_secret_is_configured(): void
    {
        $this->ingest('{"a":1}', null)->assertStatus(401);

        $this->assertSame(0, Event::count());
    }

    public function test_unsigned_webhook_is_accepted_when_no_secret_is_configured(): void
    {
        $this->source->update(['signing_secret' => null]);

        $this->ingest('{"a":1}', null)->assertStatus(202);
    }

    public function test_duplicate_idempotency_key_is_not_stored_twice(): void
    {
        $key = 'test-' . Str::random(16);

        $this->ingest('{"a":1}', 'topsecret', $key)->assertStatus(202);
        $this->ingest('{"a":1}', 'topsecret', $key)
            ->assertOk()
            ->assertJson(['status' => 'duplicate']);

        $this->assertSame(1, Event::count());
        Queue::assertPushed(DeliverWebhookJob::class, 1);
    }

    public function test_database_unique_index_catches_duplicates_when_redis_has_forgotten_the_key(): void
    {
        $key = 'test-' . Str::random(16);

        Event::create([
            'source_id'       => $this->source->id,
            'idempotency_key' => $key,
            'headers'         => [],
            'payload'         => ['a' => 1],
            'raw_body'        => '{"a":1}',
        ]);

        // Only assert on the response: after a unique violation PostgreSQL aborts the
        // surrounding test transaction, so further queries in this test would fail.
        $this->ingest('{"a":2}', 'topsecret', $key)
            ->assertOk()
            ->assertJson(['status' => 'duplicate']);
    }

    public function test_non_json_body_is_stored_under_raw(): void
    {
        $this->ingest('hello world', 'topsecret', null, null, 'text/plain')->assertStatus(202);

        $this->assertSame(['_raw' => 'hello world'], Event::sole()->payload);
    }

    public function test_body_that_is_not_valid_utf8_is_rejected(): void
    {
        $this->ingest("\xff\xfe\xfd")->assertStatus(415);

        $this->assertSame(0, Event::count());
    }

    public function test_inactive_source_returns_404(): void
    {
        $this->source->update(['is_active' => false]);

        $this->ingest('{"a":1}')->assertStatus(404);
    }

    public function test_unknown_source_returns_404(): void
    {
        $this->ingest('{"a":1}', 'topsecret', null, (string) Str::uuid())->assertStatus(404);
    }

    public function test_authorization_and_cookie_headers_are_not_stored(): void
    {
        $body = '{"a":1}';

        $this->call(
            'POST',
            '/api/v1/ingest/' . $this->source->id,
            [], [], [],
            $this->transformHeadersToServerVars([
                'Content-Type'        => 'application/json',
                'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $body, 'topsecret'),
                'Authorization'       => 'Bearer super-secret-token',
            ]),
            $body,
        )->assertStatus(202);

        $headers = Event::sole()->headers;
        $this->assertArrayNotHasKey('authorization', $headers);
        $this->assertArrayNotHasKey('cookie', $headers);
    }
}