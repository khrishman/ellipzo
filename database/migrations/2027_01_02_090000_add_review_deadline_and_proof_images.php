<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Review deadlines, one "revise" round and image proof.
 *
 * campaigns.review_days: how long the advertiser has to review each
 * proof. Past submissions.review_due_at a pending proof is approved and
 * paid by the scheduler (campaigns:process).
 *
 * campaigns.proof_images_required: how many screenshots a worker must
 * upload with their proof (0 = none required, they may still add some).
 *
 * submissions: the advertiser may send a pending proof back once
 * (revision_count) with a note. The worker then has until
 * revision_due_at to send new proof, or the scheduler rejects it and
 * frees the slot. auto_approved marks proofs approved by the deadline
 * rather than by a person.
 *
 * Proofs already pending when this runs get a deadline counted from now,
 * not from when they were sent, so nothing is auto-approved the moment
 * this is deployed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->unsignedTinyInteger('review_days')->default(3)->after('task_url');
            $table->unsignedTinyInteger('proof_images_required')->default(0)->after('review_days');
        });

        Schema::table('campaign_submissions', function (Blueprint $table) {
            $table->timestamp('review_due_at')->nullable()->after('proof_url');
            $table->unsignedTinyInteger('revision_count')->default(0)->after('review_due_at');
            $table->text('revision_note')->nullable()->after('revision_count');
            $table->timestamp('revision_requested_at')->nullable()->after('revision_note');
            $table->timestamp('revision_due_at')->nullable()->after('revision_requested_at');
            $table->timestamp('resubmitted_at')->nullable()->after('revision_due_at');
            $table->boolean('auto_approved')->default(false)->after('reviewed_at');

            $table->index(['status', 'review_due_at']);
            $table->index(['status', 'revision_due_at']);
        });

        Schema::create('campaign_submission_images', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('submission_id')->constrained('campaign_submissions')->restrictOnDelete();
            $table->string('disk', 40);
            $table->string('path', 255);
            $table->string('mime_type', 40);
            $table->unsignedInteger('size_bytes');
            $table->unsignedTinyInteger('position');
            $table->timestamps();

            $table->index(['submission_id', 'position']);
        });

        $days = max(1, (int) config('campaigns.review_days', 3));

        DB::table('campaign_submissions')
            ->where('status', 'pending')
            ->update(['review_due_at' => Carbon::now()->addDays($days)]);
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_submission_images');

        Schema::table('campaign_submissions', function (Blueprint $table) {
            $table->dropIndex(['status', 'review_due_at']);
            $table->dropIndex(['status', 'revision_due_at']);
            $table->dropColumn([
                'review_due_at',
                'revision_count',
                'revision_note',
                'revision_requested_at',
                'revision_due_at',
                'resubmitted_at',
                'auto_approved',
            ]);
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['review_days', 'proof_images_required']);
        });
    }
};
