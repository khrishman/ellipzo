<?php

declare(strict_types=1);

namespace App\Http\Requests\Campaign;

use App\Domain\Campaign\Data\LiveCampaignChanges;
use App\Domain\Campaign\Enums\WorkerAudience;
use App\Domain\Campaign\Services\WorkerStats;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Field shape for changing a running or paused campaign. CampaignService
 * checks the business rules (slot limits, balance, countries) again.
 */
class LiveCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'add_slots' => ['required', 'integer', 'min:0', 'max:'.(int) config('campaigns.max_top_up_slots', 10000)],
            'ends_at' => ['nullable', 'date', 'after:now'],
            'countries' => ['array', 'max:50'],
            'countries.*' => ['string', 'size:2', 'distinct', 'exists:countries,code'],
            'worker_audience' => ['required', Rule::enum(WorkerAudience::class)],
            'min_worker_level' => ['required', 'integer', 'min:0', 'max:'.WorkerStats::maxLevel()],
            'daily_limit' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('campaigns.max_slots')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ends_at.after' => 'The end date must be in the future.',
        ];
    }

    public function toChanges(): LiveCampaignChanges
    {
        return new LiveCampaignChanges(
            addSlots: $this->integer('add_slots'),
            endsAt: $this->filled('ends_at') ? Carbon::parse($this->string('ends_at')->toString())->utc() : null,
            countryCodes: array_values(array_map(
                fn (mixed $code): string => strtoupper((string) $code),
                (array) $this->input('countries', []),
            )),
            workerAudience: WorkerAudience::from($this->string('worker_audience')->toString()),
            minWorkerLevel: $this->integer('min_worker_level'),
            dailyLimit: $this->filled('daily_limit') ? $this->integer('daily_limit') : null,
        );
    }
}
