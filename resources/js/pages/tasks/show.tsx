import { Head, Link, useForm, usePage } from '@inertiajs/react';
import type { ChangeEvent, FormEvent, ReactElement, ReactNode } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate, formatMoney } from '@/lib/format';
import { advertiserRecordText } from '@/lib/workers';
import type { AdvertiserReviewRecord, TaskItem, WorkerSubmission } from '@/types/campaigns';

interface TaskShowProps {
    task: TaskItem;
    canSubmit: boolean;
    maxProofImages: number;
    maxProofImageKilobytes: number;
    submission: WorkerSubmission | null;
    advertiserRecord?: AdvertiserReviewRecord;
}

interface ProofFormProps {
    action: string;
    heading: string;
    submitLabel: string;
    note: string;
    imagesRequired: number;
    maxImages: number;
    maxKilobytes: number;
}

const inputClass = 'focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900';

function ProofForm({ action, heading, submitLabel, note, imagesRequired, maxImages, maxKilobytes }: ProofFormProps) {
    const { data, setData, post, processing, errors } = useForm<{ proof_text: string; proof_url: string; proof_images: File[] }>({
        proof_text: '',
        proof_url: '',
        proof_images: [],
    });
    const errorList = errors as Record<string, string | undefined>;
    const imageError = errorList.proof_images ?? Object.entries(errorList).find(([key]) => key.startsWith('proof_images.'))?.[1];
    const maxMegabytes = Math.round((maxKilobytes / 1024) * 10) / 10;

    function handleFiles(event: ChangeEvent<HTMLInputElement>) {
        setData('proof_images', Array.from(event.target.files ?? []).slice(0, maxImages));
    }

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        post(action, { preserveScroll: true, forceFormData: data.proof_images.length > 0 });
    }

    return (
        <form onSubmit={handleSubmit} className="space-y-4 rounded-lg border border-neutral-200 bg-white p-6">
            <h2 className="text-h4 text-neutral-900">{heading}</h2>

            <div>
                <label htmlFor="proof_text" className="text-label block text-neutral-700">
                    Proof
                </label>
                <textarea
                    id="proof_text"
                    required
                    maxLength={2000}
                    rows={4}
                    value={data.proof_text}
                    onChange={(e) => setData('proof_text', e.target.value)}
                    aria-invalid={errors.proof_text ? 'true' : undefined}
                    className={inputClass}
                />
                {errors.proof_text && <p className="text-body-sm mt-1.5 text-danger-text">{errors.proof_text}</p>}
            </div>

            <div>
                <label htmlFor="proof_url" className="text-label block text-neutral-700">
                    Link to your post or profile (optional)
                </label>
                <input
                    id="proof_url"
                    type="url"
                    value={data.proof_url}
                    onChange={(e) => setData('proof_url', e.target.value)}
                    aria-invalid={errors.proof_url ? 'true' : undefined}
                    className={inputClass}
                />
                {errors.proof_url && <p className="text-body-sm mt-1.5 text-danger-text">{errors.proof_url}</p>}
            </div>

            <div>
                <label htmlFor="proof_images" className="text-label block text-neutral-700">
                    {imagesRequired > 0 ? `Screenshots (${imagesRequired} required)` : 'Screenshots (optional)'}
                </label>
                <input
                    id="proof_images"
                    type="file"
                    multiple={maxImages > 1}
                    required={imagesRequired > 0}
                    accept="image/jpeg,image/png,image/webp"
                    onChange={handleFiles}
                    aria-describedby="proof-images-hint"
                    aria-invalid={imageError ? 'true' : undefined}
                    className="text-body-sm mt-1.5 block w-full text-neutral-700"
                />
                <p id="proof-images-hint" className="text-caption mt-1.5 text-neutral-500">
                    Up to {maxImages} JPEG, PNG or WebP images, {maxMegabytes} MB each. Only the advertiser and our team can see them.
                </p>
                {data.proof_images.length > 0 && (
                    <p className="text-caption mt-1 text-neutral-700">
                        {data.proof_images.length} {data.proof_images.length === 1 ? 'image' : 'images'} chosen
                    </p>
                )}
                {imageError && <p className="text-body-sm mt-1.5 text-danger-text">{imageError}</p>}
            </div>

            <p className="text-caption text-neutral-500">{note}</p>

            <Button type="submit" isLoading={processing}>
                {submitLabel}
            </Button>
        </form>
    );
}

export default function TaskShow({ task, canSubmit, maxProofImages, maxProofImageKilobytes, submission, advertiserRecord }: TaskShowProps) {
    const pageErrors = (usePage().props as { errors?: Record<string, string | undefined> }).errors ?? {};
    const generalError = pageErrors.task;
    const imagesRequired = task.proofImagesRequired ?? 0;

    return (
        <>
            <Head title={task.title} />

            <div className="max-w-2xl space-y-6">
                <Link href="/tasks" className="text-body-sm focus-ring rounded-sm text-brand-700">
                    &larr; All tasks
                </Link>

                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">{task.title}</h1>
                    <p className="text-body text-neutral-600">
                        Reward {formatMoney(task.reward)}
                        {task.endsAt && <> &middot; ends {formatDate(task.endsAt)}</>}
                    </p>
                    {advertiserRecord && <p className="text-body-sm text-neutral-500">{advertiserRecordText(advertiserRecord)}</p>}
                </div>

                <section className="space-y-3 rounded-lg border border-neutral-200 bg-white p-6" aria-labelledby="instructions-heading">
                    <h2 id="instructions-heading" className="text-h4 text-neutral-900">
                        What to do
                    </h2>
                    <p className="text-body whitespace-pre-line text-neutral-700">{task.instructions}</p>
                    {task.taskUrl && (
                        <a
                            href={task.taskUrl}
                            target="_blank"
                            rel="noopener noreferrer nofollow"
                            className="text-body-sm focus-ring break-all text-brand-700 underline"
                        >
                            Open the task link
                        </a>
                    )}
                    <h3 className="text-label pt-2 text-neutral-900">Proof to send</h3>
                    <p className="text-body-sm whitespace-pre-line text-neutral-700">{task.proofInstructions}</p>
                    {imagesRequired > 0 && (
                        <p className="text-body-sm text-neutral-700">
                            Include {imagesRequired} {imagesRequired === 1 ? 'screenshot' : 'screenshots'}.
                        </p>
                    )}
                    {task.reviewDays !== undefined && (
                        <p className="text-caption text-neutral-500">
                            The advertiser has {task.reviewDays} {task.reviewDays === 1 ? 'day' : 'days'} to review your proof. If they don&apos;t, it
                            is approved automatically.
                        </p>
                    )}
                </section>

                {submission && (
                    <section className="space-y-2 rounded-lg border border-neutral-200 bg-white p-6" aria-labelledby="submission-heading">
                        <div className="flex items-center justify-between gap-3">
                            <h2 id="submission-heading" className="text-h4 text-neutral-900">
                                Your submission
                            </h2>
                            <StatusPill status={submission.status} label={submission.statusLabel} />
                        </div>
                        <p className="text-body-sm text-neutral-600">
                            Sent {formatDate(submission.submittedAt)}
                            {submission.images.length > 0 && (
                                <>
                                    {' '}
                                    &middot; {submission.images.length} {submission.images.length === 1 ? 'screenshot' : 'screenshots'}
                                </>
                            )}
                        </p>
                        {submission.status === 'pending' && submission.reviewDueAt && (
                            <p className="text-body-sm text-neutral-700">
                                If the advertiser hasn&apos;t reviewed it by {formatDate(submission.reviewDueAt)}, it is approved automatically.
                            </p>
                        )}
                        {submission.status === 'revision_requested' && (
                            <div className="text-body-sm space-y-1 rounded-md border border-warning-border bg-warning-bg px-4 py-3 text-warning-text">
                                <p>The advertiser asked you to change your proof: {submission.revisionNote}</p>
                                {submission.canResubmit && submission.revisionDueAt && (
                                    <p>Send new proof by {formatDate(submission.revisionDueAt)} to keep your place.</p>
                                )}
                            </div>
                        )}
                        {submission.status === 'approved' && (
                            <p className="text-body-sm text-neutral-700">
                                {submission.autoApproved && 'Approved automatically after the review deadline. '}
                                {submission.isAvailable
                                    ? 'The reward is in your available balance.'
                                    : `The reward is on hold until ${formatDate(submission.availableAt)}, then it moves to your available balance.`}
                            </p>
                        )}
                        {submission.rejectionReason && <p className="text-body-sm text-danger-text">Reason: {submission.rejectionReason}</p>}
                    </section>
                )}

                {generalError && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {generalError}
                    </p>
                )}

                {canSubmit && (
                    <ProofForm
                        action={`/tasks/${task.id}/submissions`}
                        heading="Send your proof"
                        submitLabel="Send proof"
                        note="You can send proof for each task once."
                        imagesRequired={imagesRequired}
                        maxImages={maxProofImages}
                        maxKilobytes={maxProofImageKilobytes}
                    />
                )}

                {submission?.canResubmit && (
                    <ProofForm
                        action={`/tasks/${task.id}/submissions/resubmit`}
                        heading="Send new proof"
                        submitLabel="Send new proof"
                        note="Your new proof replaces what you sent before, screenshots included."
                        imagesRequired={imagesRequired}
                        maxImages={maxProofImages}
                        maxKilobytes={maxProofImageKilobytes}
                    />
                )}
            </div>
        </>
    );
}

TaskShow.layout = (page: ReactElement) => <AppLayout pageTitle="Task">{page as ReactNode}</AppLayout>;
