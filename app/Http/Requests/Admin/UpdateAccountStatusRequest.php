<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\AccountStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAccountStatusRequest extends FormRequest
{
    /**
     * Gated by users.status.manage on the route, and re-checked by
     * AccountStatusTransitioner against a locked row.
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
            'status' => ['required', 'string', Rule::enum(AccountStatus::class)],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }
}
