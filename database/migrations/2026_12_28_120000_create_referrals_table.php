<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Referrals: each user gets a referral code (made the first time they
     * open their referrals page), and a referral row records who invited
     * whom at sign-up. A user can only ever be referred once.
     *
     * commission_bps and commission_ends_at are the terms the friend
     * joined under, so a later config change only affects new sign-ups.
     * commission_earned_atomic is a running total of referral_commission
     * postings for this referral, updated in the same transaction as
     * each posting; the ledger stays the source of truth.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('referral_code', 16)->nullable()->unique();
        });

        Schema::create('referrals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('referrer_id');
            $table->foreignId('referred_id')->unique();
            $table->unsignedSmallInteger('commission_bps');
            $table->timestamp('commission_ends_at')->nullable();
            $table->unsignedBigInteger('commission_earned_atomic')->default(0);
            $table->timestamp('disqualified_at')->nullable();
            $table->string('disqualified_reason', 40)->nullable();
            $table->timestamps();

            $table->index(['referrer_id', 'created_at']);

            $table->foreign('referrer_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('referred_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['referral_code']);
            $table->dropColumn('referral_code');
        });
    }
};
