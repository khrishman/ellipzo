import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactElement, ReactNode } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import { SubmissionReviewCard } from '@/components/domain/submission-review-card';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate, formatMoney } from '@/lib/format';
import type { CampaignDetail, ReviewSubmission } from '@/types/campaigns';

interface CampaignShowProps {
    campaign: CampaignDetail;
    actions: {
        canEdit: boolean;
        canSubmit: boolean;
        canPause: boolean;
        canResume: boolean;
        canFinish: boolean;
        canChangeLive?: boolean;
        canDuplicate?: boolean;
    };
    submissions: ReviewSubmission[];
}

type Action = 'submit' | 'pause' | 'resume' | 'finish' | 'duplicate';

const notices: Record<Action, string> = {
    duplicate: 'Copied into a new draft.',
    submit: 'Sent for review. We reserve the budget when we approve it.',
    pause: 'Campaign paused. Nobody new can start it until you resume.',
    resume: 'Campaign resumed.',
    finish: 'Campaign finished. Budget for unclaimed slots is back in your advertising balance.',
};

export default function CampaignShow({ campaign, actions, submissions }: CampaignShowProps) {
    const [busy, setBusy] = useState<Action | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    function run(action: Action) {
        if (action === 'finish' && !window.confirm('Finish this campaign? Nobody else will be able to do it.')) {
            return;
        }

        setBusy(action);
        setNotice(null);
        setError(null);
        router.post(
            `/advertise/campaigns/${campaign.id}/${action}`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => setNotice(notices[action]),
                onError: (errors) => setError(errors.campaign ?? 'That did not work. Try again.'),
                onFinish: () => setBusy(null),
            },
        );
    }

    return (
        <>
            <Head title={campaign.title} />

            <div className="space-y-6">
                <Link href="/advertise/campaigns" className="text-body-sm focus-ring rounded-sm text-brand-700">
                    &larr; My campaigns
                </Link>

                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="space-y-2">
                        <h1 className="text-h1 text-neutral-900">{campaign.title}</h1>
                        <StatusPill status={campaign.status} label={campaign.statusLabel} />
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {actions.canEdit && (
                            <Button asChild variant="secondary">
                                <Link href={`/advertise/campaigns/${campaign.id}/edit`}>Edit</Link>
                            </Button>
                        )}
                        {actions.canChangeLive && (
                            <Button asChild variant="secondary">
                                <Link href={`/advertise/campaigns/${campaign.id}/change`}>Add slots or change</Link>
                            </Button>
                        )}
                        {actions.canDuplicate && (
                            <Button variant="secondary" isLoading={busy === 'duplicate'} onClick={() => run('duplicate')}>
                                Copy to new draft
                            </Button>
                        )}
                        {actions.canSubmit && (
                            <Button isLoading={busy === 'submit'} onClick={() => run('submit')}>
                                Send for review
                            </Button>
                        )}
                        {actions.canPause && (
                            <Button variant="secondary" isLoading={busy === 'pause'} onClick={() => run('pause')}>
                                Pause
                            </Button>
                        )}
                        {actions.canResume && (
                            <Button isLoading={busy === 'resume'} onClick={() => run('resume')}>
                                Resume
                            </Button>
                        )}
                        {actions.canFinish && (
                            <Button variant="danger-ghost" isLoading={busy === 'finish'} onClick={() => run('finish')}>
                                Finish
                            </Button>
                        )}
                    </div>
                </div>

                {notice && (
                    <p className="text-body-sm rounded-md border border-success-200 bg-success-50 px-4 py-3 text-success-700" role="status">
                        {notice}
                    </p>
                )}
                {error && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {error}
                    </p>
                )}
                {campaign.reviewNote && campaign.status === 'draft' && (
                    <p className="text-body-sm rounded-md border border-warning-border bg-warning-bg px-4 py-3 text-warning-text" role="status">
                        Our team sent this back: {campaign.reviewNote}
                    </p>
                )}

                <dl className="grid grid-cols-2 gap-4 rounded-lg border border-neutral-200 bg-white p-6 sm:grid-cols-4">
                    <div>
                        <dt className="text-caption text-neutral-500">Reward each</dt>
                        <dd className="text-body font-medium text-neutral-900">{formatMoney(campaign.reward)}</dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Ellipzo fee each</dt>
                        <dd className="text-body font-medium text-neutral-900">
                            {formatMoney(campaign.platformFee)} ({campaign.platformFeePercent}%)
                        </dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Budget</dt>
                        <dd className="text-body font-medium text-neutral-900">{formatMoney(campaign.budget)}</dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Approved</dt>
                        <dd className="text-body font-medium text-neutral-900">
                            {campaign.approvedCount} of {campaign.slots}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Spent</dt>
                        <dd className="text-body font-medium text-neutral-900">{formatMoney(campaign.spent)}</dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Starts</dt>
                        <dd className="text-body-sm text-neutral-900">{campaign.startsAt ? formatDate(campaign.startsAt) : 'When approved'}</dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Ends</dt>
                        <dd className="text-body-sm text-neutral-900">{campaign.endsAt ? formatDate(campaign.endsAt) : 'When all slots are done'}</dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Review time</dt>
                        <dd className="text-body-sm text-neutral-900">
                            {campaign.reviewDays} {campaign.reviewDays === 1 ? 'day' : 'days'}, then approved automatically
                        </dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Screenshots</dt>
                        <dd className="text-body-sm text-neutral-900">
                            {campaign.proofImagesRequired === 0 ? 'Not required' : `${campaign.proofImagesRequired} required`}
                        </dd>
                    </div>
                    <div className="col-span-2">
                        <dt className="text-caption text-neutral-500">Countries</dt>
                        <dd className="text-body-sm text-neutral-900">
                            {campaign.countries.length === 0 ? 'Every supported country' : campaign.countries.map((c) => c.name).join(', ')}
                        </dd>
                    </div>
                    <div className="col-span-2">
                        <dt className="text-caption text-neutral-500">Who can do it</dt>
                        <dd className="text-body-sm text-neutral-900">
                            {campaign.workerAudienceLabel}
                            {campaign.minWorkerLevel > 0 ? `, level ${campaign.minWorkerLevel} and up` : ''}
                            {campaign.dailyLimit ? `, at most ${campaign.dailyLimit} a day` : ''}
                        </dd>
                    </div>
                </dl>

                {campaign.topUps.length > 0 && (
                    <section className="space-y-2 rounded-lg border border-neutral-200 bg-white p-6" aria-labelledby="top-ups-heading">
                        <h2 id="top-ups-heading" className="text-h4 text-neutral-900">
                            Slots added
                        </h2>
                        <ul className="text-body-sm space-y-1 text-neutral-700">
                            {campaign.topUps.map((topUp) => (
                                <li key={topUp.id}>
                                    {topUp.slotsAdded} slots for {formatMoney(topUp.amount)} on {formatDate(topUp.createdAt)}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <section className="space-y-2 rounded-lg border border-neutral-200 bg-white p-6">
                    <h2 className="text-h4 text-neutral-900">Instructions</h2>
                    <p className="text-body-sm whitespace-pre-line text-neutral-700">{campaign.instructions}</p>
                    <h3 className="text-label pt-2 text-neutral-900">Proof to send</h3>
                    <p className="text-body-sm whitespace-pre-line text-neutral-700">{campaign.proofInstructions}</p>
                    {campaign.taskUrl && <p className="text-body-sm break-all text-neutral-700">Link: {campaign.taskUrl}</p>}
                </section>

                <section className="space-y-3" aria-labelledby="submissions-heading">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 id="submissions-heading" className="text-h4 text-neutral-900">
                            Submissions
                        </h2>
                        {submissions.length > 0 && (
                            <a
                                href={`/advertise/campaigns/${campaign.id}/submissions.csv`}
                                className="text-body-sm focus-ring rounded-sm text-brand-700"
                            >
                                Download CSV
                            </a>
                        )}
                    </div>
                    {submissions.length === 0 ? (
                        <p className="text-body-sm text-neutral-500">No submissions yet.</p>
                    ) : (
                        <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                            {submissions.map((submission) => (
                                <SubmissionReviewCard
                                    key={submission.id}
                                    submission={submission}
                                    actionBase="/advertise/submissions"
                                    onDone={setNotice}
                                    listActions
                                />
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}

CampaignShow.layout = (page: ReactElement) => <AppLayout pageTitle="Campaign">{page as ReactNode}</AppLayout>;
