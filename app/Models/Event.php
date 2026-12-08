<?php

namespace App\Models;

use App\Enums\EventStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Immutable log of incoming webhooks: only `status` ever changes. */
class Event extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $attributes = ['status' => 'pending'];

    protected $fillable = [
        'source_id', 'idempotency_key', 'headers', 'payload', 'raw_body', 'status', 'received_at',
    ];

    protected function casts(): array
    {
        return [
            'headers'     => 'array',
            'payload'     => 'array',
            'status'      => EventStatus::class,
            'received_at' => 'datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    public function deliveryAttempts(): HasMany
    {
        return $this->hasMany(DeliveryAttempt::class);
    }

    /** Best-effort event name from the common payload keys: "type", "event" or "action". */
    public function type(): ?string
    {
        foreach (['type', 'event', 'action'] as $key) {
            $value = $this->payload[$key] ?? null;

            if (is_string($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Mark the event delivered once EVERY destination of its source has a 2xx attempt.
     * Never overrides 'failed'. Reads fresh values because parallel jobs update the same row.
     */
    public function refreshStatus(): void
    {
        $current = static::whereKey($this->id)->value('status');
        if ($current === EventStatus::Failed->value) {
            return;
        }

        // Deleted destinations no longer count, and their old successes must not count either
        $destinationIds = Destination::where('source_id', $this->source_id)->pluck('id');
        if ($destinationIds->isEmpty()) {
            return;
        }

        $delivered = DeliveryAttempt::where('event_id', $this->id)
            ->whereBetween('response_status_code', [200, 299])
            ->whereIn('destination_id', $destinationIds)
            ->distinct()
            ->count('destination_id');

        if ($delivered >= $destinationIds->count()) {
            static::whereKey($this->id)
                ->where('status', '!=', EventStatus::Failed->value)
                ->update(['status' => EventStatus::Delivered->value]);
        }
    }
}
