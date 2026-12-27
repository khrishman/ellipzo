<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The route is gated by deposits.approve (routes/admin.php), and
 * DepositService re-checks it - this only validates field shape.
 */
class ApproveDepositRequest extends FormRequest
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
            'received_amount' => ['nullable', 'string', 'max:20'],
            'exchange_rate' => ['nullable', 'string', 'max:20'],
        ];
    }
}
