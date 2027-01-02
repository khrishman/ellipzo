<?php

declare(strict_types=1);

namespace Tests\Feature\Risk\Concerns;

use App\Domain\Risk\Enums\RiskFlagKind;
use App\Domain\Risk\Services\RiskFlagService;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Models\User;

trait BuildsRiskFixtures
{
    /**
     * Two accounts flagged for sharing a device; the first has an open
     * withdrawal, paused by the flag.
     *
     * @return array{0: User, 1: User, 2: WithdrawalRequest}
     */
    protected function flaggedPair(): array
    {
        [$first] = $this->fundedWithdrawalUser();
        [$second] = $this->fundedWithdrawalUser();
        $withdrawal = $this->withdrawals()->request($first, 'esewa', '9811111111', '5');

        $flags = app(RiskFlagService::class);
        $flags->raise($first, RiskFlagKind::SharedDevice, [], [$second->id], ['user:'.$second->id]);
        $flags->raise($second, RiskFlagKind::SharedDevice, [], [$first->id], ['user:'.$first->id]);

        return [$first, $second, $withdrawal->fresh()];
    }
}
