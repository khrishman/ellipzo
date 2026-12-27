<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Field shape only. Which methods exist, what a valid destination looks
 * like, limits and balance are all decided by WithdrawalService.
 */
class StoreWithdrawalRequest extends FormRequest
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
            'method' => ['required', 'string', 'max:40'],
            'destination' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'string', 'max:30'],
        ];
    }
}
