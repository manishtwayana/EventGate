<?php

namespace App\Jobs;

use App\Events\EventStatusChanged;
use App\Models\DeliveryAttempt;
use App\Models\Destination;
use App\Models\Event;
use App\Support\SsrfGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class DeliverWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Releases caused by per-destination rate limiting must not count as failures,
    // so attempts are unlimited and only unhandled exceptions are capped.
    public int $tries = 0;
    public int $maxExceptions = 3;
    public int $timeout = 30;

    /** Seconds before retry 1, 2, 3, ... (the last value repeats). */
    private const BACKOFF = [10, 60, 300, 1800, 7200];

    public function __construct(
        public string $eventId,
        public string $destinationId,
        public int $attempt = 1,
        // Attempts already recorded by earlier runs (a replay), used only for numbering
        public int $offset = 0,
    ) {}

    public function handle(): void
    {
        $event = Event::find($this->eventId);
        $destination = Destination::find($this->destinationId);   // soft-deleted ones are not found

        // The source or destination was deleted after this job was queued
        if ($event === null || $destination === null) {
            return;
        }

        // At-least-once safety net: never re-deliver what already succeeded.
        $alreadyDelivered = $event->deliveryAttempts()
            ->where('destination_id', $destination->id)
            ->whereBetween('response_status_code', [200, 299])
            ->exists();
        if ($alreadyDelivered) {
            return;
        }

        // Protect fragile targets: per-destination requests-per-minute limit.
        if ($limit = $destination->rate_limit_per_minute) {
            $key = "dest:{$destination->id}";
            if (! RateLimiter::attempt($key, $limit, fn () => true, 60)) {
                $this->release(RateLimiter::availableIn($key) + random_int(0, 3));
                return;
            }
        }

        $start = hrtime(true);
        $status = $body = $error = null;
        $unsafe = false;

        try {
            SsrfGuard::assertSafe($destination->target_url);

            $response = Http::timeout(10)
                ->withoutRedirecting()   // a redirect could point at an internal address
                ->withHeaders(array_merge($destination->custom_headers ?? [], [
                    'X-Gateway-Event-Id' => $event->id,
                    'X-Gateway-Attempt'  => (string) ($this->offset + $this->attempt),
                ]))
                ->withBody(
                    $event->raw_body,
                    $event->headers['content-type'][0] ?? 'application/json'
                )
                ->post($destination->target_url);

            $status = $response->status();
            $body = mb_strcut($response->body(), 0, 2048);
        } catch (\InvalidArgumentException $e) {
            $error = Str::limit($e->getMessage(), 250);
            $unsafe = true;   // blocked target: retrying cannot help
        } catch (\Throwable $e) {
            $error = Str::limit($e->getMessage(), 250);
        }

        DeliveryAttempt::create([
            'event_id'             => $event->id,
            'destination_id'       => $destination->id,
            'attempt_number'       => $this->offset + $this->attempt,
            'response_status_code' => $status,
            'response_body'        => $body,
            'error_message'        => $error,
            'latency_ms'           => (int) ((hrtime(true) - $start) / 1_000_000),
        ]);

        $success = $status !== null && $status >= 200 && $status < 300;
        $retryable = ! $unsafe
            && ($status === null || $status >= 500 || in_array($status, [408, 429], true));

        if ($success) {
            $event->refreshStatus();   // 'delivered' only once every destination has succeeded
        } elseif ($retryable && $this->attempt <= $destination->max_retries) {
            $delay = self::BACKOFF[$this->attempt - 1] ?? end(self::BACKOFF);

            Event::whereKey($event->id)->where('status', '!=', 'failed')->update(['status' => 'retrying']);

            self::dispatch($event->id, $destination->id, $this->attempt + 1, $this->offset)
                ->onQueue('deliveries')
                ->delay(now()->addSeconds($delay + random_int(0, 5)));
        } else {
            // Retries exhausted or permanent error: this is the dead-letter state.
            $event->update(['status' => 'failed']);
        }

        EventStatusChanged::dispatch($event->fresh());   // live update for the dashboard
    }

    /** Unhandled crash after $maxExceptions: surface it as a failed event. */
    public function failed(\Throwable $e): void
    {
        Event::whereKey($this->eventId)->update(['status' => 'failed']);
    }
}
