<?php

namespace App\Console\Commands;

use App\Jobs\DeliverWebhookJob;
use App\Models\Event;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RedispatchPendingEvents extends Command
{
    private const MAX_AGE_HOURS = 24;

    protected $signature = 'events:redispatch-pending {--older-than=2 : Minutes an event must have been pending}';

    protected $description = 'Re-queue events that were stored but never dispatched (e.g. Redis was down)';

    public function handle(): int
    {
        $count = 0;

        Event::query()
            ->where('status', 'pending')
            ->where('received_at', '<', now()->subMinutes((int) $this->option('older-than')))
            // Anything older than a day is stuck for a reason that retrying every minute will
            // not fix; scanning it forever would only waste database time
            ->where('received_at', '>', now()->subHours(self::MAX_AGE_HOURS))
            // A source without destinations has nothing to deliver, so its events stay pending
            ->whereHas('source.destinations')
            ->whereDoesntHave('deliveryAttempts')
            ->with('source.destinations:id,source_id')
            ->chunkById(200, function ($events) use (&$count) {
                foreach ($events as $event) {
                    // Don't re-queue the same event every minute while a backlog drains.
                    if (! Cache::add("redispatched:{$event->id}", 1, 900)) {
                        continue;
                    }

                    foreach ($event->source->destinations as $destination) {
                        DeliverWebhookJob::dispatch($event->id, $destination->id)->onQueue('deliveries');
                    }
                    $count++;
                }
            });

        $this->info("Re-queued {$count} event(s).");

        return self::SUCCESS;
    }
}
