<?php

declare(strict_types=1);

namespace App\Http\Requests\Support;

use App\Domain\Support\Services\SupportService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Field shape only. Categories, linked items, limits and the screenshot's
 * real content type are all checked by SupportService.
 */
class StoreSupportTicketRequest extends FormRequest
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
            'category' => ['required', 'string', 'max:20'],
            'subject' => ['required', 'string', 'max:120'],
            'message' => ['required', 'string', 'max:'.SupportService::maxMessageLength()],
            'item' => ['nullable', 'string', 'max:26'],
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
