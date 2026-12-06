<?php

namespace App\Console\Commands;

use App\Jobs\DeliverWebhookJob;
use App\Models\Event;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RedispatchPendingEvents extends Command
{
    protected $signature = 'events:redispatch-pending {--older-than=2 : Minutes an event must have been pending}';

    protected $description = 'Re-queue events that were stored but never dispatched (e.g. Redis was down)';

    public function handle(): int
    {
        $count = 0;

        Event::query()
            ->where('status', 'pending')
            ->where('received_at', '<', now()->subMinutes((int) $this->option('older-than')))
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
