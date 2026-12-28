<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Platform fee snapshots.
 *
 * campaigns: the fee rate (basis points), who pays it, and the fee per
 * approved task, fixed when the campaign is sent for review. budget_atomic
 * keeps meaning "what approval reserves" (slots x cost per task).
 *
 * campaign_submissions: the worker's amount and the fee, copied from the
 * campaign when the worker submits.
 *
 * Every campaign and submission that already exists gets a 0% fee and a
 * worker amount equal to its reward, so budgets already reserved and
 * rewards already approved or on hold stay exactly as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->unsignedSmallInteger('platform_fee_bps')->default(0)->after('reward_atomic');
            $table->string('platform_fee_mode', 20)->default('on_top')->after('platform_fee_bps');
            $table->unsignedBigInteger('platform_fee_atomic')->default(0)->after('platform_fee_mode');
        });

        Schema::table('campaign_submissions', function (Blueprint $table) {
            $table->unsignedBigInteger('worker_amount_atomic')->default(0)->after('reward_atomic');
            $table->unsignedBigInteger('platform_fee_atomic')->default(0)->after('worker_amount_atomic');
        });

        DB::table('campaign_submissions')->update(['worker_amount_atomic' => DB::raw('reward_atomic')]);
    }

    public function down(): void
    {
        Schema::table('campaign_submissions', function (Blueprint $table) {
            $table->dropColumn(['worker_amount_atomic', 'platform_fee_atomic']);
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['platform_fee_bps', 'platform_fee_mode', 'platform_fee_atomic']);
        });
    }
};
