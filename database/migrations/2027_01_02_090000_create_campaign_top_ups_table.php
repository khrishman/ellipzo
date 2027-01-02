<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slots an advertiser added to a campaign after it went live. Each row is
 * one fund_reservation in the ledger (business reference
 * fund_reservation:campaign_top_up:{id}), so the extra budget is moved from
 * advertising_available to advertising_reserved exactly once.
 *
 * cost_per_task_atomic is the campaign's cost per task (worker reward +
 * platform fee) at the time, which never changes once a campaign is live.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_top_ups', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('campaign_id')->constrained('campaigns')->restrictOnDelete();
            $table->foreignId('advertiser_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('slots_added');
            $table->unsignedBigInteger('cost_per_task_atomic');
            $table->unsignedBigInteger('amount_atomic');
            $table->timestamps();

            $table->index(['campaign_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_top_ups');
    }
};
