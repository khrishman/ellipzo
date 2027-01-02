<?php

declare(strict_types=1);

namespace App\Http\Requests\Campaign;

use App\Domain\Campaign\Services\ProofImageStore;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Proof for a task, or new proof after the advertiser asked for changes.
 * SubmissionService checks the screenshots again from their own bytes
 * and against the number the campaign requires.
 */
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
            'proof_images' => ['nullable', 'array', 'max:'.ProofImageStore::maxPerSubmission()],
            'proof_images.*' => ['file', 'mimetypes:'.implode(',', array_keys(ProofImageStore::MIME_TYPES)), 'max:'.ProofImageStore::maxKilobytes()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'proof_images.max' => 'You can add at most :max screenshots.',
            'proof_images.*.mimetypes' => 'Screenshots must be JPEG, PNG or WebP images.',
            'proof_images.*.max' => 'Each screenshot can be at most :max KB.',
        ];
    }

    /**
     * @return list<UploadedFile>
     */
    public function proofImages(): array
    {
        $files = $this->file('proof_images', []);

        return array_values(array_filter(is_array($files) ? $files : [$files], fn (mixed $file): bool => $file instanceof UploadedFile));
    }
}
