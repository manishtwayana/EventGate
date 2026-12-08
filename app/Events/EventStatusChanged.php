<?php

namespace App\Events;

use App\Models\Event;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class EventStatusChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Event $event) {}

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
        return 'event.status-changed';
    }

    public function broadcastWith(): array
    {
        return [
            'id'       => $this->event->id,
            'status'   => $this->event->status->value,
            'attempts' => $this->event->deliveryAttempts()->count(),
        ];
    }
}
