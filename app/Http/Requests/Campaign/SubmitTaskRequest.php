<?php

declare(strict_types=1);

namespace App\Http\Requests\Campaign;

use Illuminate\Foundation\Http\FormRequest;

class SubmitTaskRequest extends FormRequest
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
            'proof_text' => ['required', 'string', 'max:2000'],
            'proof_url' => ['nullable', 'url:https,http', 'max:2048'],
        ];
    }
}
