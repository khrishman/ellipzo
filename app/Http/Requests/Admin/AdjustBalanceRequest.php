<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Domain\Admin\Services\AdminUserPresenter;
use App\Domain\Wallet\Enums\AdministrativeAdjustmentDirection;
use App\Domain\Wallet\Enums\WalletAccountType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdjustBalanceRequest extends FormRequest
{
    /**
     * Gated by ledger.adjust on the route, and re-checked by
     * AdministrativeAdjustmentService. These rules mirror the limits
     * SubmitAdministrativeAdjustmentCommand enforces, so a bad value is
     * a form error rather than an exception.
     */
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
            'account' => ['required', 'string', Rule::in(array_map(
                fn (WalletAccountType $type): string => $type->value,
                AdminUserPresenter::ADJUSTABLE_ACCOUNT_TYPES,
            ))],
            'direction' => ['required', 'string', Rule::enum(AdministrativeAdjustmentDirection::class)],
            // USD with up to 6 decimals, the ledger's own precision.
            'amount' => ['required', 'string', 'regex:/^(0|[1-9]\d{0,8})(\.\d{1,6})?$/', 'not_regex:/^0(\.0+)?$/'],
            'reason' => ['required', 'string', 'min:10', 'max:1000', 'not_regex:/[\x00-\x1F\x7F]/'],
            'description' => ['nullable', 'string', 'max:255', 'not_regex:/[\x00-\x1F\x7F]/'],
            // Generated once per open form, so a double click or a retry
            // replays the same adjustment instead of posting it twice.
            'idempotency_key' => ['required', 'string', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.regex' => 'Enter an amount in USD, like 5 or 2.50.',
            'amount.not_regex' => 'The amount must be more than zero.',
            'reason.not_regex' => 'Keep the reason on one line.',
            'description.not_regex' => 'Keep the note on one line.',
        ];
    }
}
