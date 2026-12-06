<?php

namespace App\Http\Controllers\Api;

use App\Events\EventReceived;
use App\Http\Controllers\Controller;
use App\Jobs\DeliverWebhookJob;
use App\Models\Event;
use App\Models\Source;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class IngestController extends Controller
{
    private const MAX_BODY_BYTES = 1_048_576;   // 1 MB
    private const IDEMPOTENCY_TTL = 86_400;     // 24 h

    public function __invoke(Request $request, string $sourceUuid): JsonResponse
    {
        // Short cache keeps the hot path off PostgreSQL for the source lookup.
        $source = Cache::remember(
            "source:{$sourceUuid}",
            30,
            fn () => Source::with('destinations:id,source_id')->find($sourceUuid)
        );

        abort_if(! $source || ! $source->is_active, 404);

        $raw = $request->getContent();
        abort_if(strlen($raw) > self::MAX_BODY_BYTES, 413);
        abort_unless(mb_check_encoding($raw, 'UTF-8'), 415, 'Body must be valid UTF-8');

        // 1. Verify HMAC signature (optional per source), over the RAW body.
        if ($source->signing_secret) {
            $provided = $source->signature_header
                ? (string) $request->header($source->signature_header)
                : '';
            $provided = preg_replace('/^sha256=/', '', $provided);
            $expected = hash_hmac('sha256', $raw, $source->signing_secret);

            abort_unless(hash_equals($expected, $provided), 401, 'Invalid signature');
        }

        // 2. Idempotency: fast Redis check first, PostgreSQL unique index is the real guarantee.
        $idempotencyKey = $request->header('Idempotency-Key');
        $redisKey = null;

        if ($idempotencyKey !== null) {
            abort_if(strlen($idempotencyKey) > 255, 422, 'Idempotency-Key too long');

            $redisKey = "idem:{$source->id}:" . hash('sha256', $idempotencyKey);
            $isNew = Redis::set($redisKey, 1, 'EX', self::IDEMPOTENCY_TTL, 'NX');

            if (! $isNew) {
                return response()->json(['status' => 'duplicate'], 200);
            }
        }

        // 3. Save the event (raw body kept so deliveries forward the exact bytes received).
        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            $payload = ['_raw' => $raw];   // non-JSON bodies are still logged
        }

        try {
            $event = Event::create([
                'source_id'       => $source->id,
                'idempotency_key' => $idempotencyKey,
                'headers'         => collect($request->headers->all())
                                        ->except(['cookie', 'authorization'])
                                        ->all(),
                'payload'         => $payload,
                'raw_body'        => $raw,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Redis was empty (flushed/expired) but the database knows this key: still a duplicate.
            return response()->json(['status' => 'duplicate'], 200);
        } catch (\Throwable $e) {
            // Release the Redis key so the sender's retry is not wrongly rejected.
            if ($redisKey) {
                Redis::del($redisKey);
            }
            throw $e;
        }

        // 4. Fan out: one job per destination. The event is already stored, so a queue
        //    failure must not turn into an error for the sender; the sweeper command
        //    (events:redispatch-pending) will pick up anything left 'pending'.
        try {
            foreach ($source->destinations as $destination) {
                DeliverWebhookJob::dispatch($event->id, $destination->id)
                    ->onQueue('deliveries')
                    ->afterCommit();   // safe if this block is ever wrapped in a transaction
            }
            EventReceived::dispatch($event);   // ShouldBroadcast, routed to the 'broadcasts' queue
        } catch (\Throwable $e) {
            Log::error('Failed to queue event', ['event' => $event->id, 'error' => $e->getMessage()]);
        }

        return response()->json(['id' => $event->id], 202);
    }
}
