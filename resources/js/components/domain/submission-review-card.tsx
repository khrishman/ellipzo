import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import { formatDate, formatMoney } from '@/lib/format';
import { workerStatsText } from '@/lib/workers';
import type { ReviewSubmission, WorkerListType } from '@/types/campaigns';

interface SubmissionReviewCardProps {
    submission: ReviewSubmission;
    /** URL prefix for approve/reject, e.g. /advertise/submissions or /admin/submissions. */
    actionBase: string;
    showCampaign?: boolean;
    onDone?: (message: string) => void;
    /** Show "Favourite" and "Block" buttons (advertiser pages only). */
    listActions?: boolean;
    /** Show a checkbox for bulk review. */
    selected?: boolean;
    onToggleSelected?: () => void;
}

const listNotices: Record<WorkerListType, string> = {
    favourite: 'Added to your favourite workers.',
    blocked: 'Worker blocked. They won’t see your tasks from now on. Proof they already sent still needs your review.',
};

function workerLabel(worker: ReviewSubmission['worker']): string {
    if (worker.name) {
        return worker.username ? `${worker.name} (@${worker.username}, ${worker.email})` : `${worker.name} (${worker.email})`;
    }

    return worker.username ? `@${worker.username}` : 'A worker';
}

type Mode = 'reject' | 'revise' | null;

export function SubmissionReviewCard({
    submission,
    actionBase,
    showCampaign = false,
    onDone,
    listActions = false,
    selected,
    onToggleSelected,
}: SubmissionReviewCardProps) {
    const [mode, setMode] = useState<Mode>(null);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState<'approve' | 'reject' | 'revise' | WorkerListType | null>(null);
    const [error, setError] = useState<string | null>(null);

    function addToList(list: WorkerListType) {
        if (list === 'blocked' && !window.confirm('Block this worker? They won’t see any of your tasks.')) {
            return;
        }

        setBusy(list);
        setError(null);
        router.post(
            `/advertise/submissions/${submission.id}/worker-list`,
            { list },
            {
                preserveScroll: true,
                onSuccess: () => onDone?.(listNotices[list]),
                onError: (errors) => setError(errors.workers ?? errors.list ?? 'That did not work. Try again.'),
                onFinish: () => setBusy(null),
            },
        );
    }

    function approve() {
        setBusy('approve');
        setError(null);
        router.post(
            `${actionBase}/${submission.id}/approve`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => onDone?.('Submission approved. The reward is on hold for the worker until the hold period ends.'),
                onError: (errors) => setError(errors.review ?? 'Could not approve this submission.'),
                onFinish: () => setBusy(null),
            },
        );
    }

    function sendNote(event: FormEvent) {
        event.preventDefault();

        if (mode === null) {
            return;
        }

        const action = mode;
        setBusy(action);
        setError(null);
        router.post(
            `${actionBase}/${submission.id}/${action}`,
            { reason },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setMode(null);
                    setReason('');
                    onDone?.(
                        action === 'reject' ? 'Submission rejected.' : 'Sent back to the worker to fix. They have a few days to send new proof.',
                    );
                },
                onError: (errors) =>
                    setError(
                        errors.reason ?? errors.review ?? (action === 'reject' ? 'Could not reject this submission.' : 'Could not send this back.'),
                    ),
                onFinish: () => setBusy(null),
            },
        );
    }

    return (
        <li className="space-y-3 p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex items-start gap-3">
                    {onToggleSelected && submission.canReview && (
                        <input
                            type="checkbox"
                            className="mt-1"
                            checked={selected ?? false}
                            onChange={onToggleSelected}
                            aria-label={`Select proof from ${workerLabel(submission.worker)}`}
                        />
                    )}
                    <div className="space-y-1">
                        {showCampaign && <p className="text-body font-medium text-neutral-900">{submission.campaignTitle}</p>}
                        <p className="text-body-sm text-neutral-600">
                            {workerLabel(submission.worker)} &middot; sent {formatDate(submission.submittedAt)} &middot;{' '}
                            {formatMoney(submission.reward)}
                        </p>
                        {submission.worker.stats && (
                            <p className="text-caption text-neutral-500" data-testid="worker-stats">
                                {workerStatsText(submission.worker.stats)}
                                {submission.worker.list === 'favourite' && ' · Favourite'}
                                {submission.worker.list === 'blocked' && ' · Blocked'}
                            </p>
                        )}
                    </div>
                </div>
                <StatusPill status={submission.status} label={submission.statusLabel} />
            </div>

            <div className="rounded-md bg-neutral-50 p-3">
                <p className="text-caption text-neutral-500">
                    {submission.resubmittedAt ? `New proof, sent ${formatDate(submission.resubmittedAt)}` : 'Proof'}
                </p>
                <p className="text-body-sm whitespace-pre-line text-neutral-900">{submission.proofText}</p>
                {submission.proofUrl && (
                    <a
                        href={submission.proofUrl}
                        target="_blank"
                        rel="noopener noreferrer nofollow"
                        className="text-body-sm focus-ring break-all text-brand-700 underline"
                    >
                        {submission.proofUrl}
                    </a>
                )}
                {submission.images.length > 0 && (
                    <ul className="mt-2 flex flex-wrap gap-2" aria-label="Screenshots">
                        {submission.images.map((image, index) => (
                            <li key={image.id}>
                                <a href={image.url} target="_blank" rel="noopener noreferrer" className="focus-ring block rounded-md">
                                    <img
                                        src={image.url}
                                        alt={`Screenshot ${index + 1}`}
                                        loading="lazy"
                                        className="size-24 rounded-md border border-neutral-200 bg-white object-cover"
                                    />
                                </a>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            {submission.canReview && submission.reviewDueAt && (
                <p className="text-body-sm text-neutral-600">
                    Review by {formatDate(submission.reviewDueAt)}, or it is approved and paid automatically.
                </p>
            )}
            {submission.status === 'revision_requested' && (
                <p className="text-body-sm text-warning-text">
                    Sent back to the worker: {submission.revisionNote}
                    {submission.revisionDueAt && <> &middot; new proof due {formatDate(submission.revisionDueAt)}</>}
                </p>
            )}
            {submission.autoApproved && <p className="text-body-sm text-neutral-600">Approved automatically after the review deadline.</p>}
            {submission.rejectionReason && <p className="text-body-sm text-danger-text">Reason: {submission.rejectionReason}</p>}

            {error && (
                <p className="text-body-sm text-danger-text" role="alert">
                    {error}
                </p>
            )}

            {submission.canReview && mode === null && (
                <div className="flex flex-wrap gap-2">
                    <Button size="sm" variant="success" isLoading={busy === 'approve'} onClick={approve}>
                        Approve
                    </Button>
                    {submission.canRevise && (
                        <Button size="sm" variant="secondary" onClick={() => setMode('revise')}>
                            Ask for changes
                        </Button>
                    )}
                    <Button size="sm" variant="secondary" onClick={() => setMode('reject')}>
                        Reject
                    </Button>
                </div>
            )}

            {listActions && (
                <div className="flex flex-wrap gap-2">
                    {submission.worker.list !== 'favourite' && (
                        <Button size="sm" variant="ghost" isLoading={busy === 'favourite'} onClick={() => addToList('favourite')}>
                            Add to favourites
                        </Button>
                    )}
                    {submission.worker.list !== 'blocked' && (
                        <Button size="sm" variant="ghost" isLoading={busy === 'blocked'} onClick={() => addToList('blocked')}>
                            Block worker
                        </Button>
                    )}
                </div>
            )}

            {submission.canReview && mode !== null && (
                <form onSubmit={sendNote} className="space-y-2">
                    <label htmlFor={`reason-${submission.id}`} className="text-label block text-neutral-700">
                        {mode === 'reject'
                            ? 'Why are you rejecting it? The worker will see this.'
                            : 'What should the worker change? They can send new proof once.'}
                    </label>
                    <textarea
                        id={`reason-${submission.id}`}
                        required
                        minLength={3}
                        maxLength={1000}
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        className="focus-ring block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                        rows={2}
                    />
                    <div className="flex gap-2">
                        {mode === 'reject' ? (
                            <Button size="sm" variant="danger" type="submit" isLoading={busy === 'reject'}>
                                Reject submission
                            </Button>
                        ) : (
                            <Button size="sm" type="submit" isLoading={busy === 'revise'}>
                                Send back to fix
                            </Button>
                        )}
                        <Button size="sm" variant="ghost" type="button" onClick={() => setMode(null)}>
                            Cancel
                        </Button>
                    </div>
                </form>
            )}
        </li>
    );
}
