<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Data;

use App\Domain\Campaign\Enums\WorkerAudience;
use Illuminate\Support\Carbon;

/**
 * What an advertiser can change on a running or paused campaign. The
 * task itself (title, steps, proof, link, reward) stays as staff approved
 * it, so workers who already started aren't caught out and nobody can
 * swap in a task staff never saw.
 */
final readonly class LiveCampaignChanges
{
    /**
     * @param  int  $addSlots  slots to add and fund now (0 for none)
     * @param  int|null  $dailyLimit  most new submissions per day, null for no limit
     * @param  list<string>  $countryCodes  ISO alpha-2, upper case; empty means every open country
     */
    public function __construct(
        public int $addSlots,
        public ?Carbon $endsAt,
        public array $countryCodes,
        public WorkerAudience $workerAudience,
        public int $minWorkerLevel,
        public ?int $dailyLimit = null,
    ) {}
}
