<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sources', function (Blueprint $table) {
            $table->uuid('id')->primary();   // public identifier used in /api/v1/ingest/{id}
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug')->nullable()->unique();   // display only
            $table->text('signing_secret')->nullable();     // 'encrypted' cast in the model
            $table->string('signature_header')->nullable(); // e.g. X-Hub-Signature-256
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('workspace_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sources');
    }
};
