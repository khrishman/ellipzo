<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advertiser campaigns. One campaign is one task that up to `slots`
 * workers can complete for `reward_atomic` each (USD, 6 decimals, same
 * scale as the ledger). The budget is reward x slots and is reserved on
 * the ledger when staff approve the campaign.
 *
 * slots_claimed counts pending + approved submissions and is only ever
 * changed while the campaign row is locked, so it can never pass slots.
 * approved_count counts approved submissions (money already paid out of
 * the reservation). Empty campaign_countries means "every country where
 * earning is enabled".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('advertiser_id')->constrained('users')->restrictOnDelete();
            $table->string('title', 120);
            $table->text('instructions');
            $table->text('proof_instructions');
            $table->string('task_url', 2048)->nullable();
            $table->unsignedBigInteger('reward_atomic');
            $table->unsignedInteger('slots');
            $table->unsignedBigInteger('budget_atomic');
            $table->unsignedInteger('slots_claimed')->default(0);
            $table->unsignedInteger('approved_count')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 20);
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['advertiser_id', 'created_at']);
        });

        Schema::create('campaign_countries', function (Blueprint $table) {
            $table->foreignUlid('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->char('country_code', 2);
            $table->foreign('country_code')->references('code')->on('countries')->restrictOnDelete();

            $table->primary(['campaign_id', 'country_code']);
            $table->index('country_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_countries');
        Schema::dropIfExists('campaigns');
    }
};
