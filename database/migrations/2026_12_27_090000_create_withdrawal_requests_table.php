<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A withdrawal request and its whole lifecycle. The money itself only
     * ever moves through ledger transactions (withdrawal_hold,
     * withdrawal_settlement, withdrawal_release) linked from here - this
     * table never holds a balance of its own.
     */
    public function up(): void
    {
        Schema::create('withdrawal_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id');
            $table->string('payout_method', 40);
            $table->string('payout_mode', 20);
            $table->string('destination', 100);
            $table->unsignedBigInteger('amount_atomic');
            $table->char('currency_code', 3)->default('USD');
            $table->string('status', 20)->default('pending');

            // 1 while the request is open (pending/processing), NULL once
            // it is finished. NULLs never collide in a unique index on
            // MySQL, MariaDB or SQLite, so (user_id, open_flag) allows any
            // number of finished requests but at most one open one per
            // user - enforced by the database, not just application code.
            $table->unsignedTinyInteger('open_flag')
                ->nullable()
                ->storedAs("case when status in ('pending', 'processing') then 1 else null end");

            $table->ulid('hold_transaction_id')->nullable();
            $table->ulid('settlement_transaction_id')->nullable();
            $table->ulid('release_transaction_id')->nullable();

            $table->foreignId('claimed_by')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->foreignId('processed_by')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->string('external_reference', 100)->nullable();
            $table->unsignedBigInteger('payout_amount_minor')->nullable();
            $table->char('payout_currency', 3)->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->string('correlation_id', 36);
            $table->timestamps();

            $table->unique(['user_id', 'open_flag'], 'withdrawal_requests_one_open_per_user');
            $table->unique(['payout_method', 'external_reference'], 'withdrawal_requests_method_reference_unique');
            $table->unique('hold_transaction_id');
            $table->unique('settlement_transaction_id');
            $table->unique('release_transaction_id');
            $table->index(['status', 'created_at']);

            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('claimed_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('processed_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('hold_transaction_id')->references('id')->on('ledger_transactions')->restrictOnDelete();
            $table->foreign('settlement_transaction_id')->references('id')->on('ledger_transactions')->restrictOnDelete();
            $table->foreign('release_transaction_id')->references('id')->on('ledger_transactions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('withdrawal_requests');
    }
};
