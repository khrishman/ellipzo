<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every payout account (an eSewa or Khalti number, say) a user has
     * withdrawn to, stored only as a keyed hash so the same account can be
     * spotted across users without keeping a second plain copy of it.
     * Also adds the "held for review" fields a withdrawal gets when its
     * payout account is shared with another Ellipzo user.
     */
    public function up(): void
    {
        Schema::create('payout_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('method', 40);
            $table->char('account_hash', 64);
            $table->timestamps();

            $table->unique(['user_id', 'method', 'account_hash'], 'payout_accounts_user_method_hash_unique');
            $table->index(['method', 'account_hash'], 'payout_accounts_method_hash_index');

            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::table('withdrawal_requests', function (Blueprint $table) {
            $table->string('review_reason', 255)->nullable()->after('rejection_reason');
            $table->timestamp('review_flagged_at')->nullable()->after('review_reason');
            $table->foreignId('review_cleared_by')->nullable()->after('review_flagged_at');
            $table->timestamp('review_cleared_at')->nullable()->after('review_cleared_by');

            $table->foreign('review_cleared_by')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table) {
            $table->dropForeign(['review_cleared_by']);
            $table->dropColumn(['review_reason', 'review_flagged_at', 'review_cleared_by', 'review_cleared_at']);
        });

        Schema::dropIfExists('payout_accounts');
    }
};
