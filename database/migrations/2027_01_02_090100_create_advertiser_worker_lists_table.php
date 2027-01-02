<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An advertiser's own lists of workers: "blocked" workers can't see or do
 * any of the advertiser's tasks, "favourite" workers can do tasks limited
 * to favourites. A worker is on at most one of an advertiser's lists.
 *
 * Campaigns get who may do them: worker_audience (everyone or favourites)
 * and min_worker_level (0 = any level, see config/campaigns.php), plus an
 * optional daily_limit on new submissions per day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advertiser_worker_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advertiser_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('worker_id')->constrained('users')->cascadeOnDelete();
            $table->string('list', 20);
            $table->timestamps();

            $table->unique(['advertiser_id', 'worker_id']);
            $table->index(['worker_id', 'list']);
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->string('worker_audience', 20)->default('everyone')->after('ends_at');
            $table->unsignedTinyInteger('min_worker_level')->default(0)->after('worker_audience');
            $table->unsignedInteger('daily_limit')->nullable()->after('min_worker_level');
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['worker_audience', 'min_worker_level', 'daily_limit']);
        });

        Schema::dropIfExists('advertiser_worker_lists');
    }
};
