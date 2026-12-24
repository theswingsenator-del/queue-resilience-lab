<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The evidence table and the support view: one row per upstream attempt.
        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->uuid('refresh_id');                       // one logical refresh across retries
            $table->string('job_uuid', 64)->nullable();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->enum('handler', ['legacy', 'fixed']);
            $table->unsignedSmallInteger('upstream_attempt')->default(0);   // counted by us
            $table->unsignedSmallInteger('queue_attempt')->default(0);      // Laravel attempts()
            $table->timestamp('eligible_at', 3)->nullable();
            $table->timestamp('started_at', 3)->nullable();
            $table->timestamp('finished_at', 3)->nullable();
            $table->unsignedInteger('wait_ms')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->enum('outcome', [
                'success',
                'stale_revision',
                'duplicate_revision',
                'invalid_response',
                'rate_limited',
                'server_error',
                'timeout',
                'connection_error',
                'permanent_error',
                'deferred_cooldown',
                'budget_exhausted',
            ]);
            $table->unsignedBigInteger('revision_received')->nullable();
            $table->unsignedBigInteger('revision_stored_before')->nullable();
            $table->boolean('applied')->default(false);
            $table->text('error_detail')->nullable();

            $table->index(['account_id', 'started_at']);
            $table->index(['profile_id', 'started_at']);
            $table->index('refresh_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
    }
};
