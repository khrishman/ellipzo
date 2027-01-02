<?php

declare(strict_types=1);

namespace App\Http\Requests\Campaign;

use App\Domain\Campaign\Data\CampaignInput;
use App\Domain\Campaign\Enums\WorkerAudience;
use App\Domain\Campaign\Services\ProofImageStore;
use App\Domain\Campaign\Services\WorkerStats;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Field shape for creating or editing a draft campaign. Business limits
 * (reward range, slot range, schedule, which countries are open) are
 * checked again by CampaignService. The page sends dates as ISO 8601
 * with the browser's offset, so they're stored in UTC correctly.
 */
class CampaignFormRequest extends FormRequest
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
            'title' => ['required', 'string', 'max:120'],
            'instructions' => ['required', 'string', 'max:5000'],
            'proof_instructions' => ['required', 'string', 'max:2000'],
            'task_url' => ['nullable', 'url:https,http', 'max:2048'],
            'reward' => ['required', 'string', 'regex:/^(0|[1-9]\d{0,5})(\.\d{1,6})?$/'],
            'slots' => ['required', 'integer', 'min:1', 'max:'.(int) config('campaigns.max_slots')],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:now'],
            'review_days' => ['nullable', 'integer', 'min:'.max(1, (int) config('campaigns.min_review_days', 1)), 'max:'.(int) config('campaigns.max_review_days', 14)],
            'proof_images_required' => ['nullable', 'integer', 'min:0', 'max:'.ProofImageStore::maxPerSubmission()],
            'countries' => ['array', 'max:50'],
            'countries.*' => ['string', 'size:2', 'distinct', 'exists:countries,code'],
            'worker_audience' => ['nullable', Rule::enum(WorkerAudience::class)],
            'min_worker_level' => ['nullable', 'integer', 'min:0', 'max:'.WorkerStats::maxLevel()],
            'daily_limit' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('campaigns.max_slots')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reward.regex' => 'Enter the reward in USD, for example 0.25.',
            'ends_at.after' => 'The end date must be in the future.',
            'review_days.min' => 'Give yourself at least :min day to review each proof.',
            'review_days.max' => 'The review time can be at most :max days.',
            'proof_images_required.max' => 'You can ask for at most :max screenshots.',
        ];
    }

    public function toInput(): CampaignInput
    {
        $taskUrl = $this->string('task_url')->trim()->toString();

        return new CampaignInput(
            title: $this->string('title')->trim()->toString(),
            instructions: $this->string('instructions')->trim()->toString(),
            proofInstructions: $this->string('proof_instructions')->trim()->toString(),
            taskUrl: $taskUrl === '' ? null : $taskUrl,
            reward: Money::fromDecimalString($this->string('reward')->toString(), Currency::USD),
            slots: $this->integer('slots'),
            startsAt: $this->filled('starts_at') ? Carbon::parse($this->string('starts_at')->toString())->utc() : null,
            endsAt: $this->filled('ends_at') ? Carbon::parse($this->string('ends_at')->toString())->utc() : null,
            countryCodes: array_values(array_map(
                fn (mixed $code): string => strtoupper((string) $code),
                (array) $this->input('countries', []),
            )),
            reviewDays: $this->filled('review_days') ? $this->integer('review_days') : null,
            proofImagesRequired: $this->filled('proof_images_required') ? $this->integer('proof_images_required') : 0,
            workerAudience: WorkerAudience::tryFrom($this->string('worker_audience')->toString()) ?? WorkerAudience::Everyone,
            minWorkerLevel: $this->integer('min_worker_level'),
            dailyLimit: $this->filled('daily_limit') ? $this->integer('daily_limit') : null,
        );
    }
}
