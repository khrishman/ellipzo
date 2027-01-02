<?php

use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Campaign\Models\CampaignSubmissionImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Screenshot proof on task submissions.
beforeEach(function () {
    config(['campaigns.platform_fee_percent' => '0']);
    Storage::fake('local');
});

/** A real 1x1 PNG, so the file's own bytes say image/png. */
function proofPng(string $name = 'shot.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent(
        $name,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='),
    );
}

function imageError(callable $action): ?CampaignErrorCode
{
    try {
        $action();
    } catch (CampaignException $exception) {
        return $exception->reason;
    }

    return null;
}

test('an advertiser can require screenshots, within the limit', function () {
    $advertiser = $this->fundedAdvertiser();

    expect($this->campaignService()->create($advertiser, $this->campaignInput(proofImagesRequired: 2))->proof_images_required)->toBe(2);
    expect(imageError(fn () => $this->campaignService()->create($advertiser, $this->campaignInput(proofImagesRequired: 6))))
        ->toBe(CampaignErrorCode::InvalidProofImageCount);
});

test('the campaign form saves the review time and screenshot count', function () {
    $advertiser = $this->fundedAdvertiser();

    $this->actingAs($advertiser)->post('/advertise/campaigns', [
        'title' => 'Follow us',
        'instructions' => 'Follow the page.',
        'proof_instructions' => 'Screenshot of the follow.',
        'reward' => '0.20',
        'slots' => 5,
        'review_days' => 5,
        'proof_images_required' => 1,
    ])->assertRedirect();

    $campaign = Campaign::query()->where('advertiser_id', $advertiser->id)->sole();
    expect($campaign->review_days)->toBe(5);
    expect($campaign->proof_images_required)->toBe(1);

    $this->actingAs($advertiser)->post('/advertise/campaigns', [
        'title' => 'Bad',
        'instructions' => 'x',
        'proof_instructions' => 'x',
        'reward' => '0.20',
        'slots' => 5,
        'review_days' => 60,
        'proof_images_required' => 9,
    ])->assertSessionHasErrors(['review_days', 'proof_images_required']);
});

test('a worker must send the screenshots a task requires', function () {
    $campaign = $this->activeCampaign($this->fundedAdvertiser());
    $campaign->forceFill(['proof_images_required' => 2])->save();
    $worker = $this->eligibleUser();

    expect(imageError(fn () => $this->submissionService()->submit($worker, $campaign->fresh(), 'done', null, [proofPng()])))
        ->toBe(CampaignErrorCode::ProofImagesRequired);
    expect(CampaignSubmission::count())->toBe(0);
    expect(Storage::disk('local')->allFiles())->toBe([]);

    $submission = $this->submissionService()->submit($worker, $campaign->fresh(), 'done', null, [proofPng('a.png'), proofPng('b.png')]);

    $images = $submission->images()->get();
    expect($images)->toHaveCount(2);
    expect($images[0]->position)->toBe(0);
    expect($images[0]->mime_type)->toBe('image/png');
    expect($images[0]->path)->toStartWith('proof-images/'.$campaign->id.'/');
    expect($images[0]->path)->toEndWith('.png');
    Storage::disk('local')->assertExists($images[0]->path);
});

test('files that are not JPEG, PNG or WebP are refused, whatever they are called', function () {
    $campaign = $this->activeCampaign($this->fundedAdvertiser());
    $worker = $this->eligibleUser();

    $script = UploadedFile::fake()->createWithContent('shot.png', '<?php echo "hi";');
    $svg = UploadedFile::fake()->createWithContent('shot.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

    expect(imageError(fn () => $this->submissionService()->submit($worker, $campaign, 'done', null, [$script])))->toBe(CampaignErrorCode::InvalidProofImage);
    expect(imageError(fn () => $this->submissionService()->submit($worker, $campaign, 'done', null, [$svg])))->toBe(CampaignErrorCode::InvalidProofImage);
    expect(CampaignSubmission::count())->toBe(0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('screenshots are limited in number and size', function () {
    config(['campaigns.proof_images.max_per_submission' => 2, 'campaigns.proof_images.max_kilobytes' => 1]);
    $campaign = $this->activeCampaign($this->fundedAdvertiser());
    $worker = $this->eligibleUser();

    expect(imageError(fn () => $this->submissionService()->submit($worker, $campaign, 'done', null, [proofPng(), proofPng(), proofPng()])))
        ->toBe(CampaignErrorCode::TooManyProofImages);

    $big = UploadedFile::fake()->createWithContent('big.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=').str_repeat("\0", 2048));
    expect(imageError(fn () => $this->submissionService()->submit($worker, $campaign, 'done', null, [$big])))->toBe(CampaignErrorCode::InvalidProofImage);
});

test('stored files are removed again when the submission fails', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);

    // The advertiser can't do their own task, which fails inside the transaction after the files are written.
    expect(imageError(fn () => $this->submissionService()->submit($advertiser, $campaign, 'done', null, [proofPng()])))->toBe(CampaignErrorCode::OwnCampaign);
    expect(Storage::disk('local')->allFiles())->toBe([]);
    expect(CampaignSubmissionImage::count())->toBe(0);
});

test('a worker uploads screenshots from the task page', function () {
    $campaign = $this->activeCampaign($this->fundedAdvertiser());
    $campaign->forceFill(['proof_images_required' => 1])->save();
    $worker = $this->eligibleUser();

    $this->actingAs($worker)->get('/tasks/'.$campaign->id)
        ->assertInertia(fn ($page) => $page->where('task.proofImagesRequired', 1)->where('maxProofImages', 5)->where('maxProofImageKilobytes', 5120));

    $this->actingAs($worker)->post('/tasks/'.$campaign->id.'/submissions', ['proof_text' => 'done'])
        ->assertSessionHasErrors(['task' => CampaignErrorCode::ProofImagesRequired->message()]);

    $this->actingAs($worker)->post('/tasks/'.$campaign->id.'/submissions', [
        'proof_text' => 'done',
        'proof_images' => [UploadedFile::fake()->create('notes.txt', 1, 'text/plain')],
    ])->assertSessionHasErrors('proof_images.0');

    $this->actingAs($worker)->post('/tasks/'.$campaign->id.'/submissions', ['proof_text' => 'done', 'proof_images' => [proofPng()]])
        ->assertRedirect('/tasks/'.$campaign->id);

    expect(CampaignSubmissionImage::count())->toBe(1);

    $this->actingAs($worker)->get('/tasks/'.$campaign->id)->assertInertia(fn ($page) => $page->has('submission.images', 1));
});

test('only the worker, the campaign’s advertiser and moderators can open a screenshot', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $submission = $this->submissionService()->submit($worker, $campaign, 'done', null, [proofPng()]);
    $image = $submission->images()->sole();
    $url = '/proof-images/'.$image->id;

    $this->get($url)->assertRedirect('/login');
    $this->actingAs($this->eligibleUser())->get($url)->assertNotFound();
    $this->actingAs($this->fundedAdvertiser())->get($url)->assertNotFound();
    $this->actingAs($this->moderator('finance-operator'))->get($url)->assertNotFound();

    foreach ([$worker, $advertiser, $this->moderator()] as $viewer) {
        $response = $this->actingAs($viewer)->get($url);
        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/png');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($response->headers->get('Cache-Control'))->toContain('no-store');
    }

    $this->actingAs($advertiser)->get('/advertise/reviews')
        ->assertInertia(fn ($page) => $page->where('submissions.0.images.0.url', $url));

    $this->actingAs($worker)->get('/proof-images/01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
});

test('new proof after a revision replaces the old screenshots', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $service = $this->submissionService();
    $submission = $service->submit($worker, $campaign, 'first', null, [proofPng('old.png')]);
    $oldPath = $submission->images()->sole()->path;

    $service->requestRevision($advertiser, $submission, 'Blurry, please send a clearer one.');

    $this->actingAs($worker)->post('/tasks/'.$campaign->id.'/submissions/resubmit', [
        'proof_text' => 'clearer',
        'proof_images' => [proofPng('new1.png'), proofPng('new2.png')],
    ])->assertRedirect('/tasks/'.$campaign->id);

    $images = $submission->images()->get();
    expect($images)->toHaveCount(2);
    Storage::disk('local')->assertMissing($oldPath);
    Storage::disk('local')->assertExists($images[0]->path);
    Storage::disk('local')->assertExists($images[1]->path);
});
