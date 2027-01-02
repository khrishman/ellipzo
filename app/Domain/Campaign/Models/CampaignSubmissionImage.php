<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One screenshot a worker sent as proof. The file lives on a private
 * disk and is only streamed by ProofImageController to the worker who
 * sent it, the campaign's advertiser and submission moderators. Written
 * only by ProofImageStore.
 *
 * @property string $id
 * @property string $submission_id
 * @property string $disk
 * @property string $path
 * @property string $mime_type
 * @property int $size_bytes
 * @property int $position
 */
#[Fillable([])]
class CampaignSubmissionImage extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'position' => 'integer',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(CampaignSubmission::class, 'submission_id');
    }
}
