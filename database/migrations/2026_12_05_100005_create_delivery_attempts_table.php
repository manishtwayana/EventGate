<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_attempts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('destination_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt_number');
            $table->unsignedSmallInteger('response_status_code')->nullable();
            $table->text('response_body')->nullable();   // truncated to 2 KB in the job
            $table->unsignedInteger('latency_ms');
            $table->string('error_message')->nullable();
            $table->timestampTz('attempted_at')->useCurrent();

            $table->index(['event_id', 'destination_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_attempts');
    }
};
