<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resume state for the batched production catalog import, kept in PostgreSQL rather than Redis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_import_checkpoints', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('status', 32);
            $table->unsignedInteger('total_expected')->default(0);
            $table->unsignedInteger('present_count')->default(0);
            $table->unsignedInteger('missing_count')->default(0);
            $table->unsignedInteger('last_batch_size')->default(0);
            $table->unsignedInteger('last_batch_succeeded')->default(0);
            $table->unsignedInteger('last_batch_failed')->default(0);
            $table->text('last_error')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('last_batch_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_import_checkpoints');
    }
};
