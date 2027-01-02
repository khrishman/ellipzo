<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Data;

use App\Domain\Campaign\Enums\WorkerAudience;
use App\Domain\Shared\Money\Money;
use Illuminate\Support\Carbon;

/**
 * What an advertiser can set on a draft campaign. Built by the HTTP
 * request from validated input; CampaignService re-checks the business
 * rules (reward range, slot range, schedule, countries, worker level)
 * itself.
 */
final readonly class CampaignInput
{
    /**
     * @param  list<string>  $countryCodes  ISO alpha-2, upper case; empty means every open country
     * @param  int|null  $reviewDays  days to review each proof before it is approved automatically; null uses the default
     * @param  int  $proofImagesRequired  screenshots each worker must upload (0 = none required)
     */
    public function __construct(
        public string $title,
        public string $instructions,
        public string $proofInstructions,
        public ?string $taskUrl,
        public Money $reward,
        public int $slots,
        public ?Carbon $startsAt,
        public ?Carbon $endsAt,
        public array $countryCodes,
        public ?int $reviewDays = null,
        public int $proofImagesRequired = 0,
        public WorkerAudience $workerAudience = WorkerAudience::Everyone,
        public int $minWorkerLevel = 0,
        public ?int $dailyLimit = null,
    ) {}
}
