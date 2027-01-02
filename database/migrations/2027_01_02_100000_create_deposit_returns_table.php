<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Refunds and chargebacks on credited card deposits. One row per
     * refund or dispute the card provider reports, keyed by the provider's
     * own id so the same one is never taken twice.
     *
     * amount_atomic is what went back to the payer, in USD atomic units
     * like the ledger. collected_atomic is how much of it has been taken
     * back from the advertiser's advertising balance so far (by
     * deposit_return postings); amount minus collected is still owed.
     * collect_count numbers each deposit_return posting for this row, so
     * each has its own business reference.
     */
    public function up(): void
    {
        Schema::create('deposit_returns', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('deposit_request_id');
            $table->foreignId('user_id');
            $table->string('deposit_method', 40);
            $table->string('kind', 20);
            $table->string('provider_reference', 100);
            $table->string('provider_status', 40)->nullable();
            $table->string('status', 20);
            $table->unsignedBigInteger('amount_atomic');
            $table->unsignedBigInteger('collected_atomic')->default(0);
            $table->unsignedInteger('collect_count')->default(0);
            $table->timestamp('restored_at')->nullable();
            $table->timestamps();

            $table->unique(['deposit_method', 'provider_reference']);
            $table->index(['user_id', 'status']);
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_returns');
    }
};
