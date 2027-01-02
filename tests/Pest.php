<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Campaign\Concerns\BuildsCampaignFixtures;
use Tests\Feature\Domain\Wallet\Concerns\BuildsAdministrativeAdjustmentFixtures;
use Tests\Feature\Domain\Wallet\Concerns\BuildsLedgerPostingFixtures;
use Tests\Feature\Domain\Wallet\Concerns\BuildsReversalRequestFixtures;
use Tests\Feature\Domain\Wallet\Concerns\InsertsRawLedgerRowsForTesting;
use Tests\Feature\Domain\Wallet\Concerns\IsolatesModelEventListenersForTesting;
use Tests\Feature\Referral\Concerns\BuildsReferralFixtures;
use Tests\Feature\Risk\Concerns\BuildsRiskFixtures;
use Tests\Feature\Support\Concerns\BuildsSupportFixtures;
use Tests\Feature\Wallet\Concerns\BuildsDepositFixtures;
use Tests\Feature\Wallet\Concerns\BuildsWithdrawalFixtures;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('Feature');
uses(
    InsertsRawLedgerRowsForTesting::class,
    BuildsLedgerPostingFixtures::class,
    BuildsReversalRequestFixtures::class,
    BuildsAdministrativeAdjustmentFixtures::class,
    IsolatesModelEventListenersForTesting::class,
)->in('Feature/Domain/Wallet');
uses(
    InsertsRawLedgerRowsForTesting::class,
    BuildsLedgerPostingFixtures::class,
    BuildsReversalRequestFixtures::class,
    BuildsAdministrativeAdjustmentFixtures::class,
)->in('Feature/Console');
uses(
    InsertsRawLedgerRowsForTesting::class,
    BuildsLedgerPostingFixtures::class,
    BuildsReversalRequestFixtures::class,
    BuildsAdministrativeAdjustmentFixtures::class,
    BuildsWithdrawalFixtures::class,
    BuildsDepositFixtures::class,
)->in('Feature/Wallet');
uses(
    InsertsRawLedgerRowsForTesting::class,
    BuildsLedgerPostingFixtures::class,
    BuildsReversalRequestFixtures::class,
    BuildsAdministrativeAdjustmentFixtures::class,
    BuildsWithdrawalFixtures::class,
    BuildsDepositFixtures::class,
)->in('Feature/Admin');
uses(
    InsertsRawLedgerRowsForTesting::class,
    BuildsLedgerPostingFixtures::class,
    BuildsAdministrativeAdjustmentFixtures::class,
    BuildsCampaignFixtures::class,
)->in('Feature/Campaign');
uses(
    InsertsRawLedgerRowsForTesting::class,
    BuildsLedgerPostingFixtures::class,
    BuildsAdministrativeAdjustmentFixtures::class,
    BuildsCampaignFixtures::class,
    BuildsReferralFixtures::class,
)->in('Feature/Referral');
uses(
    InsertsRawLedgerRowsForTesting::class,
    BuildsLedgerPostingFixtures::class,
    BuildsAdministrativeAdjustmentFixtures::class,
    BuildsCampaignFixtures::class,
    BuildsReferralFixtures::class,
    BuildsWithdrawalFixtures::class,
    BuildsDepositFixtures::class,
)->in('Feature/Notification');
uses(
    InsertsRawLedgerRowsForTesting::class,
    BuildsLedgerPostingFixtures::class,
    BuildsAdministrativeAdjustmentFixtures::class,
    BuildsCampaignFixtures::class,
    BuildsWithdrawalFixtures::class,
    BuildsDepositFixtures::class,
    BuildsSupportFixtures::class,
)->in('Feature/Support');
uses(
    InsertsRawLedgerRowsForTesting::class,
    BuildsLedgerPostingFixtures::class,
    BuildsReversalRequestFixtures::class,
    BuildsAdministrativeAdjustmentFixtures::class,
    BuildsWithdrawalFixtures::class,
    BuildsCampaignFixtures::class,
    BuildsRiskFixtures::class,
)->in('Feature/Risk');
