<?php

use App\Domain\Campaign\Data\PlatformFeeTerms;
use App\Domain\Campaign\Enums\PlatformFeeMode;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Campaign\Services\PlatformFeePolicy;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\WalletAccountType;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Services\LedgerBalanceReader;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use Illuminate\Support\Facades\Artisan;

function platformFeeBalance(): int
{
    $account = (new WalletAccountProvisioner)->platformFeeAccount();

    return (new LedgerBalanceReader)->currentBalance($account)->balance->atomic();
}

// ---------------------------------------------------------------
// Reading the setting
// ---------------------------------------------------------------

test('the default fee is 10% on top of the advertiser budget', function () {
    $terms = app(PlatformFeePolicy::class)->current();

    expect($terms->basisPoints)->toBe(1000);
    expect($terms->mode)->toBe(PlatformFeeMode::OnTop);
    expect($terms->percent())->toBe('10.00');
});

test('the fee rate and mode come from config', function (string $percent, string $mode, int $basisPoints) {
    config(['campaigns.platform_fee_percent' => $percent, 'campaigns.platform_fee_mode' => $mode]);

    $terms = app(PlatformFeePolicy::class)->current();

    expect($terms->basisPoints)->toBe($basisPoints);
    expect($terms->mode->value)->toBe($mode);
})->with([
    ['0', 'on_top', 0],
    ['7.5', 'on_top', 750],
    ['12.25', 'from_reward', 1225],
    ['100', 'on_top', 10_000],
]);

test('a bad fee setting fails instead of charging the wrong amount', function (string $percent, string $mode) {
    config(['campaigns.platform_fee_percent' => $percent, 'campaigns.platform_fee_mode' => $mode]);

    app(PlatformFeePolicy::class)->current();
})->with([
    ['-5', 'on_top'],
    ['ten', 'on_top'],
    ['7.555', 'on_top'],
    ['101', 'on_top'],
    ['100', 'from_reward'],
    ['10', 'half'],
])->throws(InvalidArgumentException::class);

test('the fee per task is rounded down, never up', function () {
    $terms = new PlatformFeeTerms(1000, PlatformFeeMode::OnTop);

    expect($terms->feeFor(Money::fromAtomic(15, Currency::USD))->atomic())->toBe(1);
    expect($terms->feeFor(Money::fromAtomic(19, Currency::USD))->atomic())->toBe(1);
    expect($terms->costPerTaskFor(Money::fromAtomic(19, Currency::USD))->atomic())->toBe(20);
});

// ---------------------------------------------------------------
// On top of the advertiser budget (the default)
// ---------------------------------------------------------------

test('a new campaign budget includes the fee and approval reserves all of it', function () {
    $advertiser = $this->fundedAdvertiser(20_000_000);
    $campaign = $this->activeCampaign($advertiser, '0.50', 10);

    expect($campaign->platform_fee_bps)->toBe(1000);
    expect($campaign->platform_fee_mode)->toBe(PlatformFeeMode::OnTop);
    expect($campaign->platform_fee_atomic)->toBe(50_000);
    expect($campaign->budget_atomic)->toBe(5_500_000);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(5_500_000);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(14_500_000);
    expect(platformFeeBalance())->toBe(0);
});

test('approving a task pays the worker the full reward and Ellipzo the fee in one transaction', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.50', 10);
    $worker = $this->eligibleUser(accountAgeDays: 90);
    $submission = $this->submissionService()->submit($worker, $campaign, 'done', null);

    expect($submission->worker_amount_atomic)->toBe(500_000);
    expect($submission->platform_fee_atomic)->toBe(50_000);

    $this->submissionService()->approve($advertiser, $submission);

    expect($this->balanceOf($worker, 'earning_pending'))->toBe(500_000);
    expect(platformFeeBalance())->toBe(50_000);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(5_500_000 - 550_000);

    $settlement = LedgerTransaction::query()
        ->where('type', LedgerTransactionType::SubmissionSettlement->value)
        ->where('related_entity_id', $submission->id)
        ->with('entries.walletAccount')
        ->sole();

    expect($settlement->entries)->toHaveCount(3);
    expect($settlement->entries->first(fn ($e) => $e->walletAccount->account_type === WalletAccountType::PlatformFee)->amount_atomic)->toBe(50_000);

    $this->submissionService()->matureDue(now()->addDays(8));

    expect($this->balanceOf($worker, 'earning_available'))->toBe(500_000);
    expect(platformFeeBalance())->toBe(50_000);
});

test('the fee is only charged on approved tasks and the rest of the budget comes back', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 4);
    $service = $this->submissionService();
    $workers = [$this->eligibleUser(accountAgeDays: 90), $this->eligibleUser(accountAgeDays: 90), $this->eligibleUser(accountAgeDays: 90)];

    $a = $service->submit($workers[0], $campaign, 'a', null);
    $b = $service->submit($workers[1], $campaign, 'b', null);
    $c = $service->submit($workers[2], $campaign, 'c', null);
    $service->approve($advertiser, $a);
    $service->reject($advertiser, $b, 'no');
    $this->campaignService()->finish($advertiser, $campaign);
    $service->approve($advertiser, $c);
    $service->matureDue(now()->addDays(8));

    // Two approved tasks at 1.00 + 0.10 fee each; everything else is back.
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(10_000_000 - 2_200_000);
    expect($this->balanceOf($workers[0], 'earning_available'))->toBe(1_000_000);
    expect($this->balanceOf($workers[1], 'earning_available'))->toBe(0);
    expect($this->balanceOf($workers[2], 'earning_available'))->toBe(1_000_000);
    expect(platformFeeBalance())->toBe(200_000);
    expect($campaign->fresh()->spent()->atomic())->toBe(2_200_000);
    expect($campaign->fresh()->feesEarned()->atomic())->toBe(200_000);

    $this->artisan('wallet:reconcile')->assertSuccessful();
});

test('rejecting after the campaign finished gives back that task’s reward and fee', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 2);
    $pending = $this->submissionService()->submit($this->eligibleUser(), $campaign, 'p', null);
    $this->campaignService()->finish($advertiser, $campaign);

    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(1_100_000);

    $this->submissionService()->reject($advertiser, $pending, 'no');

    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(10_000_000);
    expect(platformFeeBalance())->toBe(0);
});

test('approval fails when the balance covers the rewards but not the fee', function () {
    $advertiser = $this->fundedAdvertiser(5_000_000);
    $service = $this->campaignService();
    $campaign = $service->create($advertiser, $this->campaignInput('0.50', 10));
    $service->submitForReview($advertiser, $campaign);

    expect(fn () => $service->approve($this->moderator(), $campaign))->toThrow(CampaignException::class);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
});

// ---------------------------------------------------------------
// Taken from the worker's reward
// ---------------------------------------------------------------

test('in from_reward mode the advertiser pays the reward and the worker gets reward minus fee', function () {
    config(['campaigns.platform_fee_mode' => 'from_reward']);

    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '0.50', 10);

    expect($campaign->budget_atomic)->toBe(5_000_000);
    expect($campaign->workerReward()->atomic())->toBe(450_000);
    expect($campaign->costPerTask()->atomic())->toBe(500_000);

    $worker = $this->eligibleUser(accountAgeDays: 90);
    $submission = $this->submissionService()->submit($worker, $campaign, 'done', null);
    $this->submissionService()->approve($advertiser, $submission);
    $this->submissionService()->matureDue(now()->addDays(8));
    $this->campaignService()->finish($advertiser, $campaign);

    expect($this->balanceOf($worker, 'earning_available'))->toBe(450_000);
    expect(platformFeeBalance())->toBe(50_000);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(9_500_000);

    $this->artisan('wallet:reconcile')->assertSuccessful();
});

// ---------------------------------------------------------------
// Nothing already promised changes
// ---------------------------------------------------------------

test('a campaign keeps the fee it was sent for review with', function () {
    $advertiser = $this->fundedAdvertiser(20_000_000);
    $service = $this->campaignService();
    $campaign = $service->create($advertiser, $this->campaignInput('1.00', 10));
    $service->submitForReview($advertiser, $campaign);

    config(['campaigns.platform_fee_percent' => '25']);
    $approved = $service->approve($this->moderator(), $campaign);

    expect($approved->platform_fee_bps)->toBe(1000);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(11_000_000);
});

test('a draft picks up the current fee when it is sent for review', function () {
    config(['campaigns.platform_fee_percent' => '0']);
    $advertiser = $this->fundedAdvertiser(20_000_000);
    $service = $this->campaignService();
    $campaign = $service->create($advertiser, $this->campaignInput('1.00', 10));

    expect($campaign->budget_atomic)->toBe(10_000_000);

    config(['campaigns.platform_fee_percent' => '10']);
    $pending = $service->submitForReview($advertiser, $campaign);

    expect($pending->platform_fee_atomic)->toBe(100_000);
    expect($pending->budget_atomic)->toBe(11_000_000);
});

test('campaigns and held rewards from before the fee keep paying the full reward with no fee', function () {
    // Funded before the fee existed: 0% snapshot, like the migration gives
    // every existing campaign and submission.
    config(['campaigns.platform_fee_percent' => '0']);
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 3);
    $service = $this->submissionService();
    $held = $service->submit($this->eligibleUser(accountAgeDays: 90), $campaign, 'held', null);
    $service->approve($advertiser, $held);
    $waiting = $service->submit($this->eligibleUser(accountAgeDays: 90), $campaign, 'waiting', null);

    // The fee is switched on.
    config(['campaigns.platform_fee_percent' => '10']);

    $late = $service->submit($this->eligibleUser(accountAgeDays: 90), $campaign, 'late', null);
    $service->approve($advertiser, $waiting);
    $service->approve($advertiser, $late);
    $service->matureDue(now()->addDays(8));

    expect(CampaignSubmission::query()->sum('platform_fee_atomic'))->toEqual(0);
    expect($this->balanceOf($held->worker, 'earning_available'))->toBe(1_000_000);
    expect($this->balanceOf($waiting->worker, 'earning_available'))->toBe(1_000_000);
    expect($this->balanceOf($late->worker, 'earning_available'))->toBe(1_000_000);
    expect(platformFeeBalance())->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(7_000_000);
    expect($campaign->fresh()->platform_fee_bps)->toBe(0);
});

test('the migration gives existing submissions a worker amount equal to their reward and no fee', function () {
    config(['campaigns.platform_fee_percent' => '0']);
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.75', 3);
    $submission = $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);

    Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_28_090000_add_platform_fee_to_campaigns.php']);
    Artisan::call('migrate', ['--path' => 'database/migrations/2026_12_28_090000_add_platform_fee_to_campaigns.php']);

    $fresh = CampaignSubmission::query()->findOrFail($submission->id);
    $freshCampaign = Campaign::query()->findOrFail($campaign->id);

    expect($fresh->worker_amount_atomic)->toBe(750_000);
    expect($fresh->platform_fee_atomic)->toBe(0);
    expect($freshCampaign->platform_fee_bps)->toBe(0);
    expect($freshCampaign->platform_fee_mode)->toBe(PlatformFeeMode::OnTop);
    expect($freshCampaign->costPerTask()->atomic())->toBe(750_000);
});

// ---------------------------------------------------------------
// Pages
// ---------------------------------------------------------------

test('the campaign form shows the current fee and the campaign page shows its fee', function () {
    $advertiser = $this->fundedAdvertiser();

    $this->actingAs($advertiser)->get('/advertise/campaigns/create')->assertInertia(fn ($page) => $page
        ->where('limits.platformFee.basisPoints', 1000)
        ->where('limits.platformFee.percent', '10.00')
        ->where('limits.platformFee.mode', 'on_top'));

    $campaign = $this->activeCampaign($advertiser, '0.50', 10);

    $this->actingAs($advertiser)->get('/advertise/campaigns/'.$campaign->id)->assertInertia(fn ($page) => $page
        ->where('campaign.reward.formatted', '0.50')
        ->where('campaign.platformFee.formatted', '0.05')
        ->where('campaign.platformFeePercent', '10.00')
        ->where('campaign.costPerTask.formatted', '0.55')
        ->where('campaign.budget.formatted', '5.50'));
});

test('workers see what they will be paid, not the advertiser’s cost', function () {
    config(['campaigns.platform_fee_mode' => 'from_reward']);
    $advertiser = $this->fundedAdvertiser();
    $this->activeCampaign($advertiser, '0.50', 10);
    $worker = $this->eligibleUser();

    $this->actingAs($worker)->get('/tasks')->assertInertia(fn ($page) => $page
        ->where('tasks.0.reward.formatted', '0.45'));
});
