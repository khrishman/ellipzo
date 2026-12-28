<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crypto deposits and payouts (USDT and USDC on TRC20, BEP20 and
     * Solana at launch).
     *
     * Currency codes were three letters; USDT and USDC have four, so both
     * currency columns grow to ten characters. The ledger itself stays
     * USD.
     *
     * withdrawal_requests:
     *   fee_atomic       - the method's fee, fixed at request (USD atomic);
     *                      the user is sent the amount minus this
     *   payout_network   - the network a crypto payout goes out on
     *   payout_decimals  - decimals of payout_amount_minor (2 for NPR,
     *                      6 for USDT/USDC)
     *
     * deposit_requests:
     *   network              - the network a crypto deposit was sent on
     *   gateway_pay_address  - where a NOWPayments payment is to be sent
     *   gateway_pay_amount   - how much of the coin NOWPayments asked for
     */
    public function up(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table) {
            $table->string('payout_currency', 10)->nullable()->change();
        });

        Schema::table('withdrawal_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('fee_atomic')->default(0)->after('amount_atomic');
            $table->string('payout_network', 20)->nullable()->after('payout_mode');
            $table->unsignedTinyInteger('payout_decimals')->nullable()->after('payout_currency');
        });

        Schema::table('deposit_requests', function (Blueprint $table) {
            $table->string('currency', 10)->change();
        });

        Schema::table('deposit_requests', function (Blueprint $table) {
            $table->string('network', 20)->nullable()->after('deposit_mode');
            $table->string('gateway_pay_address', 120)->nullable()->after('gateway_token');
            $table->string('gateway_pay_amount', 40)->nullable()->after('gateway_pay_address');
        });
    }

    public function down(): void
    {
        Schema::table('deposit_requests', function (Blueprint $table) {
            $table->dropColumn(['network', 'gateway_pay_address', 'gateway_pay_amount']);
        });

        Schema::table('withdrawal_requests', function (Blueprint $table) {
            $table->dropColumn(['fee_atomic', 'payout_network', 'payout_decimals']);
        });

        // Narrowing back to three letters only works while no four-letter
        // currency has been stored.
        Schema::table('deposit_requests', function (Blueprint $table) {
            $table->char('currency', 3)->change();
        });

        Schema::table('withdrawal_requests', function (Blueprint $table) {
            $table->char('payout_currency', 3)->nullable()->change();
        });
    }
};
