<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Destination extends Model
{
    use HasVersion4Uuids;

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
