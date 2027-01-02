<?php

declare(strict_types=1);

namespace App\Http\Requests\Campaign;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Approve or reject up to 100 submissions at once. A rejection reason is
 * required and goes to every worker in the batch.
 */
class BulkReviewRequest extends FormRequest
{
    public const int MAX_ITEMS = 100;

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
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'ids.*' => ['required', 'string', 'ulid', 'distinct'],
            'action' => ['required', 'in:approve,reject'],
            'reason' => ['required_if:action,reject', 'nullable', 'string', 'min:3', 'max:1000'],
        ];
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_values(array_map(fn (mixed $id): string => strtolower((string) $id), (array) $this->input('ids', [])));
    }

    public function approving(): bool
    {
        return $this->input('action') === 'approve';
    }

    public function reason(): string
    {
        return trim($this->string('reason')->toString());
    }
}
