<?php

declare(strict_types=1);

namespace App\Http\Requests\Support;

use App\Domain\Support\Services\SupportService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A reply or note on a ticket. Field shape only; SupportService checks
 * who may write it and the screenshot's real content type.
 */
class SupportMessageRequest extends FormRequest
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
        $maxKilobytes = max(1, (int) config('support.attachments.max_kilobytes', 5120));

        return [
            'message' => ['required', 'string', 'max:'.SupportService::maxMessageLength()],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', "max:{$maxKilobytes}"],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'attachment.mimes' => 'The screenshot must be a JPG, PNG or WebP image.',
            'attachment.max' => 'The screenshot is too large.',
        ];
    }
}
