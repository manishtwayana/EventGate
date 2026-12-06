<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('destinations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('source_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('target_url', 2048);
            $table->jsonb('custom_headers')->default('{}');
            $table->unsignedInteger('rate_limit_per_minute')->nullable();
            $table->unsignedSmallInteger('max_retries')->default(5);
            $table->timestamps();

            $table->index('source_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('destinations');
    }
};
