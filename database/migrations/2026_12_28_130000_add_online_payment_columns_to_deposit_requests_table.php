<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Online (automatic) deposits through a payment gateway - eSewa ePay
     * and Khalti web checkout. They live in deposit_requests next to the
     * manual ones, so the advertiser's history, notifications, support
     * links and the staff queue all keep one list.
     *
     * For an online deposit external_reference is Ellipzo's own order id
     * (sent to the gateway as transaction_uuid / purchase_order_id), and
     * the gateway's own transaction code goes in gateway_transaction_id
     * once the gateway confirms the payment.
     */
    public function up(): void
    {
        Schema::table('deposit_requests', function (Blueprint $table) {
            // The gateway's id for the payment session (Khalti's pidx).
            $table->string('gateway_token', 100)->nullable()->after('proof_path');

            // The gateway's transaction code once paid, and an uppercased
            // copy that blocks the same code being credited twice - also
            // against a manual request typed with that code.
            $table->string('gateway_transaction_id', 100)->nullable()->after('gateway_token');
            $table->string('gateway_reference_key', 100)->nullable()->after('gateway_transaction_id');

            // The last status the gateway reported, when we last asked and
            // how many times.
            $table->string('gateway_status', 40)->nullable()->after('gateway_reference_key');
            $table->timestamp('gateway_checked_at')->nullable()->after('gateway_status');
            $table->unsignedInteger('gateway_check_count')->default(0)->after('gateway_checked_at');

            // NPR per 1 USD shown to the advertiser before they paid. An
            // online deposit is credited at this rate.
            $table->string('quoted_rate', 20)->nullable()->after('gateway_check_count');

            $table->timestamp('payment_expires_at')->nullable()->after('quoted_rate');
            $table->timestamp('failed_at')->nullable()->after('payment_expires_at');

            // Why an online deposit was handed to staff instead of being
            // credited by itself (for example the paid amount differs).
            $table->string('review_reason', 255)->nullable()->after('failed_at');

            $table->unique(['deposit_method', 'gateway_token'], 'deposit_requests_method_gateway_token_unique');
            $table->unique(['deposit_method', 'gateway_reference_key'], 'deposit_requests_method_gateway_reference_unique');
            $table->index(['status', 'gateway_checked_at'], 'deposit_requests_status_gateway_checked_index');
        });
    }

    public function down(): void
    {
        Schema::table('deposit_requests', function (Blueprint $table) {
            $table->dropUnique('deposit_requests_method_gateway_token_unique');
            $table->dropUnique('deposit_requests_method_gateway_reference_unique');
            $table->dropIndex('deposit_requests_status_gateway_checked_index');
            $table->dropColumn([
                'gateway_token',
                'gateway_transaction_id',
                'gateway_reference_key',
                'gateway_status',
                'gateway_checked_at',
                'gateway_check_count',
                'quoted_rate',
                'payment_expires_at',
                'failed_at',
                'review_reason',
            ]);
        });
    }
};
