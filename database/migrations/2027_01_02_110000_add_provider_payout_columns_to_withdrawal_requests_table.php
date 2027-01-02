<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payouts sent through a provider (NOWPayments' payout API) instead of
     * by hand. A request sent this way stays "processing", claimed by the
     * staff member who sent it, until the provider reports it finished
     * (then it is marked paid with the transaction hash) or it comes back
     * to staff to pay by hand.
     *
     * provider_status is the provider's own word for the payout (or
     * "unconfirmed" when Ellipzo couldn't tell whether the batch was
     * created). provider_verified_at is when staff confirmed the batch with
     * its 2FA code. provider_error keeps the last reason a provider payout
     * came back, also after the request returned to manual payment.
     */
    public function up(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table) {
            $table->string('provider', 30)->nullable()->after('external_reference');
            $table->string('provider_batch_id', 100)->nullable()->after('provider');
            $table->string('provider_payout_id', 100)->nullable()->after('provider_batch_id');
            $table->string('provider_status', 40)->nullable()->after('provider_payout_id');
            $table->string('provider_error', 255)->nullable()->after('provider_status');
            $table->foreignId('provider_sent_by')->nullable()->after('provider_error');
            $table->timestamp('provider_sent_at')->nullable()->after('provider_sent_by');
            $table->timestamp('provider_verified_at')->nullable()->after('provider_sent_at');
            $table->timestamp('provider_checked_at')->nullable()->after('provider_verified_at');

            $table->unique(['provider', 'provider_payout_id'], 'withdrawal_requests_provider_payout_unique');
            $table->index(['provider', 'provider_batch_id'], 'withdrawal_requests_provider_batch_index');
        });
    }

    public function down(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table) {
            $table->dropUnique('withdrawal_requests_provider_payout_unique');
            $table->dropIndex('withdrawal_requests_provider_batch_index');
            $table->dropColumn([
                'provider', 'provider_batch_id', 'provider_payout_id', 'provider_status', 'provider_error',
                'provider_sent_by', 'provider_sent_at', 'provider_verified_at', 'provider_checked_at',
            ]);
        });
    }
};
