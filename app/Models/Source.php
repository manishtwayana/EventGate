<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Source extends Model
{
    // Fully random v4 UUIDs: the ID is the secret part of the ingest URL.
    use HasVersion4Uuids;

    protected $fillable = [
        'workspace_id', 'name', 'slug', 'signing_secret', 'signature_header', 'is_active',
    ];

    protected $hidden = ['signing_secret'];

    protected function casts(): array
    {
        return [
            'signing_secret' => 'encrypted',
            'is_active'      => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function destinations(): HasMany
    {
        return $this->hasMany(Destination::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    public function ingestUrl(): string
    {
        return url("/api/v1/ingest/{$this->id}");
    }
}
