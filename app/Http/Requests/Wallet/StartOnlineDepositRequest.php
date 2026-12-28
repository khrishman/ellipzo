<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Field shape only; DepositService decides which methods can be paid
 * online, the limits and whole-rupee amounts.
 */
class StartOnlineDepositRequest extends FormRequest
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
            'amount' => ['required', 'string', 'max:30'],
        ];
    }
}
