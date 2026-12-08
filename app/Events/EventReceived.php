<?php

namespace App\Events;

use App\Models\Event;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class EventReceived implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Event $event) {}

    /** Keeps live-UI traffic away from the delivery workers. */
    public function broadcastQueue(): string
    {
        return 'broadcasts';
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('workspace.' . $this->event->source->workspace_id)];
    }

    public function broadcastAs(): string
    {
        return 'event.received';
    }

    /**
     * Metadata only. Reverb limits message size (about 10 KB), so payloads are
     * never broadcast; the dashboard fetches the full event when you open it.
     */
    public function broadcastWith(): array
    {
        return [
            'id'              => $this->event->id,
            'source_id'       => $this->event->source_id,
            'source_name'     => $this->event->source->name,
            'type'            => $this->event->type(),
            'idempotency_key' => $this->event->idempotency_key,
            'status'          => $this->event->status->value,
            'received_at'     => $this->event->received_at?->toIso8601String(),
        ];
    }
}
