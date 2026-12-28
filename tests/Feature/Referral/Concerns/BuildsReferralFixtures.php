<?php

declare(strict_types=1);

namespace Tests\Feature\Referral\Concerns;

use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Referral\Models\Referral;
use App\Domain\Referral\Services\ReferralService;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Builders for referral tests, on top of BuildsCampaignFixtures.
 */
trait BuildsReferralFixtures
{
    protected function publishLegalDocuments(): void
    {
        Config::set('legal.documents.terms', ['title' => 'Terms of Service', 'version' => 'test-terms-v1', 'published' => true]);
        Config::set('legal.documents.privacy', ['title' => 'Privacy Policy', 'version' => 'test-privacy-v1', 'published' => true]);
    }

    protected function referrals(): ReferralService
    {
        return app(ReferralService::class);
    }

    /** Signs $friend up as $referrer's referral, the way sign-up does. */
    protected function refer(User $referrer, User $friend): Referral
    {
        $code = $this->referrals()->codeFor($referrer);

        $referral = DB::transaction(fn () => $this->referrals()->attachWithinTransaction($friend, $code));

        expect($referral)->not->toBeNull();

        return $referral;
    }

    /** Submits, approves and matures one task for $worker. */
    protected function earnAndMature(User $worker, Campaign $campaign, User $advertiser): CampaignSubmission
    {
        $service = $this->submissionService();
        $submission = $service->submit($worker, $campaign, 'proof', null);
        $service->approve($advertiser, $submission);

        $service->matureDue(now()->addDays(30));

        return $submission->fresh();
    }

    protected function addPayoutAccount(User $user, string $hash, string $method = 'esewa'): void
    {
        DB::table('payout_accounts')->insert([
            'user_id' => $user->id,
            'method' => $method,
            'account_hash' => str_pad($hash, 64, '0'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
