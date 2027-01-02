<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Campaign\Models\CampaignSubmissionImage;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Checks, stores and removes screenshot proof for task submissions.
 *
 * Files are checked from their own bytes (never the name or the
 * browser's claim), so a renamed script or SVG is refused. They are
 * written to a private disk before the submission's database
 * transaction and removed again if that transaction fails; replaced
 * files are only deleted once the new proof has been committed.
 */
final class ProofImageStore
{
    public const array MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public static function disk(): string
    {
        return (string) config('campaigns.proof_images.disk', 'local');
    }

    public static function maxPerSubmission(): int
    {
        return max(1, (int) config('campaigns.proof_images.max_per_submission', 5));
    }

    public static function maxKilobytes(): int
    {
        return max(1, (int) config('campaigns.proof_images.max_kilobytes', 5120));
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    public function assertValid(array $files, int $required): void
    {
        if (count($files) < $required) {
            throw CampaignException::because(CampaignErrorCode::ProofImagesRequired);
        }

        if (count($files) > self::maxPerSubmission()) {
            throw CampaignException::because(CampaignErrorCode::TooManyProofImages);
        }

        foreach ($files as $file) {
            $this->mimeOf($file);
        }
    }

    /**
     * Writes the files to the private disk and runs $callback with what
     * was stored. If $callback throws, the files are deleted again.
     *
     * @template T
     *
     * @param  list<UploadedFile>  $files
     * @param  callable(list<array{path: string, mime: string, size: int}>): T  $callback
     * @return T
     */
    public function storeWhile(array $files, string $directory, callable $callback): mixed
    {
        $stored = [];

        try {
            foreach ($files as $file) {
                $mime = $this->mimeOf($file);
                $path = $file->storeAs($directory, bin2hex(random_bytes(16)).'.'.self::MIME_TYPES[$mime], ['disk' => self::disk()]);

                if (! is_string($path) || $path === '') {
                    throw CampaignException::because(CampaignErrorCode::InvalidProofImage);
                }

                $stored[] = ['path' => $path, 'mime' => $mime, 'size' => (int) $file->getSize()];
            }

            return $callback($stored);
        } catch (Throwable $exception) {
            $this->deleteNow(array_column($stored, 'path'));

            throw $exception;
        }
    }

    /**
     * Records stored files against a submission, replacing any images it
     * had. The replaced files are deleted after the transaction commits.
     *
     * @param  list<array{path: string, mime: string, size: int}>  $stored
     */
    public function attach(CampaignSubmission $submission, array $stored): void
    {
        $old = CampaignSubmissionImage::query()->where('submission_id', $submission->id)->get();

        if ($old->isNotEmpty()) {
            CampaignSubmissionImage::query()->whereKey($old->modelKeys())->delete();
            $paths = $old->pluck('path')->all();
            DB::afterCommit(fn () => $this->deleteNow($paths));
        }

        foreach (array_values($stored) as $position => $file) {
            $image = new CampaignSubmissionImage;
            $image->submission_id = $submission->id;
            $image->disk = self::disk();
            $image->path = $file['path'];
            $image->mime_type = $file['mime'];
            $image->size_bytes = $file['size'];
            $image->position = $position;
            $image->save();
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private function deleteNow(array $paths): void
    {
        if ($paths !== []) {
            Storage::disk(self::disk())->delete($paths);
        }
    }

    private function mimeOf(UploadedFile $file): string
    {
        $size = $file->getSize();

        if (! $file->isValid() || $size === false || $size < 1 || $size > self::maxKilobytes() * 1024) {
            throw CampaignException::because(CampaignErrorCode::InvalidProofImage);
        }

        $path = $file->getRealPath();
        $sniffed = is_string($path) && $path !== '' ? (new finfo(FILEINFO_MIME_TYPE))->file($path) : false;

        if (! is_string($sniffed) || ! array_key_exists($sniffed, self::MIME_TYPES)) {
            throw CampaignException::because(CampaignErrorCode::InvalidProofImage);
        }

        return $sniffed;
    }
}
