<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class Destination extends Model
{
    use HasVersion4Uuids, SoftDeletes;

    protected static function booted(): void
    {
        // The ingest endpoint caches each source's destination IDs
        $forget = fn (Destination $destination) => Cache::forget("source:{$destination->source_id}");

        static::saved($forget);
        static::deleted($forget);
        static::restored($forget);
    }

    protected $fillable = [
        'source_id', 'name', 'target_url', 'custom_headers', 'rate_limit_per_minute', 'max_retries',
    ];

    protected function casts(): array
    {
        return [
            'custom_headers'        => 'array',
            'rate_limit_per_minute' => 'integer',
            'max_retries'           => 'integer',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }
}
