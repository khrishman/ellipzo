<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Offers and surveys a worker completed on an outside offerwall, one
     * row per provider conversion (unique, so a repeated postback never
     * pays twice). Amounts are USD atomic units like the ledger: revenue
     * is what the provider pays Ellipzo, reward what the worker gets, fee
     * Ellipzo's share.
     */
    public function up(): void
    {
        Schema::create('offerwall_conversions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('provider', 40);
            $table->string('transaction_id', 100);
            $table->foreignId('user_id')->nullable();
            $table->string('offer_name', 120)->nullable();
            $table->unsignedBigInteger('revenue_atomic');
            $table->unsignedBigInteger('reward_atomic');
            $table->unsignedBigInteger('fee_atomic');
            $table->string('status', 20);
            $table->string('note', 255)->nullable();
            $table->timestamp('matures_at')->nullable();
            $table->ulid('credit_transaction_id')->nullable();
            $table->ulid('maturity_transaction_id')->nullable();
            $table->ulid('reversal_transaction_id')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'transaction_id']);
            $table->index(['status', 'matures_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offerwall_conversions');
    }
};
