<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Field shape only. Which methods exist, what a valid transaction ID looks
 * like, limits and duplicates are all decided by DepositService, which
 * also checks the screenshot's real content type.
 */
class StoreDepositRequest extends FormRequest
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
        $maxKilobytes = max(1, (int) config('deposits.proof.max_kilobytes', 5120));

        return [
            'method' => ['required', 'string', 'max:40'],
            'amount' => ['required', 'string', 'max:30'],
            'reference' => ['required', 'string', 'max:100'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', "max:{$maxKilobytes}"],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'proof.mimes' => 'The screenshot must be a JPG, PNG or WebP image.',
            'proof.max' => 'The screenshot is too large.',
        ];
    }
}
