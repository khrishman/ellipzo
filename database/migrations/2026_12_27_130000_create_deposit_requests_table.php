<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An advertiser's deposit request and its whole lifecycle. The only
     * money movement is the deposit_credit ledger transaction linked from
     * here (provider clearing -> advertising_available) - this table never
     * holds a balance of its own.
     */
    public function up(): void
    {
        Schema::create('deposit_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id');
            $table->string('deposit_method', 40);
            $table->string('deposit_mode', 20);

            // What the advertiser says they sent, in the method's currency
            // minor unit (paisa for NPR).
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);

            // The wallet's transaction ID as the advertiser typed it, and an
            // uppercased copy used only for the duplicate check.
            $table->string('external_reference', 100);
            $table->string('reference_key', 100);

            $table->string('proof_path', 255)->nullable();
            $table->string('status', 20)->default('pending');

            // The reference while the request is open or approved, NULL once
            // it is rejected or cancelled. NULLs never collide in a unique
            // index on MySQL, MariaDB or SQLite, so (deposit_method,
            // reference_lock) lets one transaction ID be credited at most
            // once, and be in at most one live request - enforced by the
            // database, not just application code. A rejected request's ID
            // can be sent again (for example after fixing a wrong amount).
            $table->string('reference_lock', 100)
                ->nullable()
                ->storedAs("case when status in ('pending', 'processing', 'approved') then reference_key else null end");

            $table->foreignId('claimed_by')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->foreignId('processed_by')->nullable();

            // Filled on approval: what really arrived, the NPR-per-USD rate
            // used, where that rate came from, and the USD credited.
            $table->unsignedBigInteger('received_amount_minor')->nullable();
            $table->string('exchange_rate', 20)->nullable();
            $table->string('exchange_rate_source', 20)->nullable();
            $table->unsignedBigInteger('credited_amount_atomic')->nullable();
            $table->ulid('credit_transaction_id')->nullable();

            $table->string('rejection_reason', 255)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('correlation_id', 36);
            $table->timestamps();

            $table->unique(['deposit_method', 'reference_lock'], 'deposit_requests_method_reference_unique');
            $table->unique('credit_transaction_id');
            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['deposit_method', 'reference_key']);

            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('claimed_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('processed_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('credit_transaction_id')->references('id')->on('ledger_transactions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_requests');
    }
};
