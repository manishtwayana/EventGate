<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->ulid('id')->primary();   // chronologically sortable
            $table->foreignUuid('source_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key')->nullable();
            $table->jsonb('headers');
            $table->jsonb('payload');        // searchable copy
            $table->text('raw_body');        // exact bytes received, forwarded on delivery
            $table->string('status', 16)->default('pending');
            $table->timestampTz('received_at')->useCurrent();

            $table->index(['source_id', 'id']);   // inspector pagination per source
        });

        DB::statement("ALTER TABLE events ADD CONSTRAINT events_status_check CHECK (status IN ('pending','delivered','retrying','failed'))");

        // jsonb_path_ops: smaller and faster for containment queries (payload @> '{...}')
        DB::statement('CREATE INDEX events_payload_gin ON events USING GIN (payload jsonb_path_ops)');

        // Source of truth for idempotency (Redis is only the fast first check)
        DB::statement('CREATE UNIQUE INDEX events_source_idempotency_uq ON events (source_id, idempotency_key) WHERE idempotency_key IS NOT NULL');

        // Keeps the sweeper (events:redispatch-pending) cheap
        DB::statement("CREATE INDEX events_pending_idx ON events (received_at) WHERE status = 'pending'");
    }

    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
