<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The route is gated by withdrawals.approve (routes/admin.php), and
 * WithdrawalService re-checks it - this only validates field shape.
 */
class MarkWithdrawalPaidRequest extends FormRequest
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
            'reference' => ['required', 'string', 'max:100'],
            'payout_amount' => ['nullable', 'string', 'max:20'],
        ];
    }
}
