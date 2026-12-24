<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('username', 100);
            $table->string('display_name')->nullable();

            // NULL = never had a valid value. 0 is a real value and must never mean "unknown".
            $table->unsignedBigInteger('likes')->nullable();
            // Strictly increasing upstream version per profile. Used for compare-and-set writes.
            $table->unsignedBigInteger('revision')->nullable();
            $table->json('data')->nullable();     // validated full profile fields we keep

            // Three distinct questions, three distinct sets of columns:
            // last attempt (any outcome), last success (only "success"), last failure (reason + detail).
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_attempt_outcome', 32)->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_failure_reason', 64)->nullable();
            $table->string('last_failure_detail')->nullable();   // short, truncated, no secrets (varchar 255)
            $table->unsignedInteger('consecutive_failures')->default(0);

            $table->timestamp('next_refresh_at')->nullable()->index();
            $table->timestamp('refresh_queued_at')->nullable()->index();   // the "already pending" marker
            $table->timestamps();

            // This index, not application code, is what prevents duplicate profiles under concurrency.
            $table->unique(['account_id', 'username']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
