<?php

declare(strict_types=1);

namespace App\Http\Controllers\Earn;

use App\Domain\Campaign\Models\CampaignSubmissionImage;
use App\Domain\Campaign\Services\SubmissionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams one screenshot from the private disk. Only the worker who sent
 * it, the advertiser who owns the campaign and staff who moderate
 * submissions may open it; everyone else gets a 404, so the route never
 * says whether an image exists. Only the three image types
 * ProofImageStore accepts are ever stored, and the response forbids
 * content sniffing and running anything.
 */
final class ProofImageController extends Controller
{
    public function __construct(private readonly SubmissionService $submissions) {}

    public function __invoke(Request $request, string $image): StreamedResponse
    {
        $user = $request->user();

        $record = CampaignSubmissionImage::query()
            ->with('submission:id,campaign_id,worker_id', 'submission.campaign:id,advertiser_id')
            ->find($image);

        $submission = $record?->submission;

        abort_if($record === null || $submission === null || $submission->campaign === null, 404);

        $allowed = $submission->worker_id === $user->id
            || $submission->campaign->advertiser_id === $user->id
            || $this->submissions->canModerate($user);

        abort_unless($allowed, 404);

        $storage = Storage::disk($record->disk);

        abort_unless($storage->exists($record->path), 404);

        return $storage->response(
            $record->path,
            'proof-'.strtolower(substr($record->id, -8)).'.'.pathinfo($record->path, PATHINFO_EXTENSION),
            [
                'Content-Type' => $record->mime_type,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
                'Content-Security-Policy' => "default-src 'none'",
            ],
            'inline',
        );
    }
}
