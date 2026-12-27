<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One worker's proof for one campaign. The unique (campaign_id,
 * worker_id) key is the hard "one submission per user per task" guard;
 * the service checks it first for a friendly message, but the database
 * has the final say under concurrent requests.
 *
 * reward_atomic is copied from the campaign at submission time.
 * available_at is when an approved reward leaves earning_pending, and
 * matured_at is set once that has happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_submissions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('campaign_id')->constrained('campaigns')->restrictOnDelete();
            $table->foreignId('worker_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 20);
            $table->text('proof_text');
            $table->string('proof_url', 2048)->nullable();
            $table->unsignedBigInteger('reward_atomic');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('matured_at')->nullable();
            $table->timestamps();

            $table->unique(['campaign_id', 'worker_id']);
            $table->index(['campaign_id', 'status', 'created_at']);
            $table->index(['worker_id', 'created_at']);
            $table->index(['status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_submissions');
    }
};
