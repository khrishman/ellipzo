<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCountryCapabilityRequest extends FormRequest
{
    /**
     * Gated by settings.manage on the route.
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
            'registration_enabled' => ['required', 'boolean'],
            'earning_enabled' => ['required', 'boolean'],
            'advertising_enabled' => ['required', 'boolean'],
            'deposits_enabled' => ['required', 'boolean'],
            'withdrawals_enabled' => ['required', 'boolean'],
            'minimum_age' => ['required', 'integer', 'between:13,99'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }
}
