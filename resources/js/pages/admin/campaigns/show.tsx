import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import AdminLayout from '@/layouts/admin-layout';
import { formatDate, formatMoney } from '@/lib/format';
import type { AdvertiserReviewRecord, CampaignDetail, MoneyAmount } from '@/types/campaigns';

interface AdminCampaignShowProps {
    campaign: CampaignDetail & { advertiser: { name: string; email: string } };
    advertiserBalance: MoneyAmount;
    balanceCoversBudget: boolean;
    canReview: boolean;
    isOwnCampaign: boolean;
    advertiserRecord?: AdvertiserReviewRecord;
}

export default function AdminCampaignShow({
    campaign,
    advertiserBalance,
    balanceCoversBudget,
    canReview,
    isOwnCampaign,
    advertiserRecord,
}: AdminCampaignShowProps) {
    const [returning, setReturning] = useState(false);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState<'approve' | 'reject' | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    function approve() {
        setBusy('approve');
        setError(null);
        router.post(
            `/admin/campaigns/${campaign.id}/approve`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => setNotice('Campaign approved and live. The budget is reserved.'),
                onError: (errors) => setError(errors.campaign ?? 'Could not approve this campaign.'),
                onFinish: () => setBusy(null),
            },
        );
    }

    function sendBack(event: FormEvent) {
        event.preventDefault();
        setBusy('reject');
        setError(null);
        router.post(
            `/admin/campaigns/${campaign.id}/reject`,
            { reason },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setReturning(false);
                    setNotice('Campaign sent back to the advertiser as a draft.');
                },
                onError: (errors) => setError(errors.reason ?? errors.campaign ?? 'Could not send this campaign back.'),
                onFinish: () => setBusy(null),
            },
        );
    }

    return (
        <>
            <Head title={campaign.title} />

            <div className="max-w-3xl space-y-6">
                <Link href="/admin/campaigns" className="text-body-sm focus-ring rounded-sm text-brand-700">
                    &larr; Campaigns
                </Link>

                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">{campaign.title}</h1>
                    <StatusPill status={campaign.status} label={campaign.statusLabel} />
                    <p className="text-body-sm text-neutral-600">
                        By {campaign.advertiser.name} ({campaign.advertiser.email}) &middot; sent for review {formatDate(campaign.submittedAt)}
                    </p>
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

                <dl className="grid grid-cols-2 gap-4 rounded-lg border border-neutral-200 bg-white p-6 sm:grid-cols-3">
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
                        <dt className="text-caption text-neutral-500">Slots</dt>
                        <dd className="text-body font-medium text-neutral-900">{campaign.slots}</dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Budget</dt>
                        <dd className="text-body font-medium text-neutral-900">{formatMoney(campaign.budget)}</dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Advertiser approves</dt>
                        <dd className="text-body text-neutral-900">
                            {advertiserRecord?.approvalRate != null
                                ? `${advertiserRecord.approvalRate}% of ${advertiserRecord.approved + advertiserRecord.rejected} reviewed`
                                : 'Nothing reviewed yet'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Advertiser balance</dt>
                        <dd className={balanceCoversBudget ? 'text-body text-neutral-900' : 'text-body text-danger-text'}>
                            {formatMoney(advertiserBalance)}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Runs</dt>
                        <dd className="text-body-sm text-neutral-900">
                            {campaign.startsAt ? formatDate(campaign.startsAt) : 'From approval'} to{' '}
                            {campaign.endsAt ? formatDate(campaign.endsAt) : 'no end date'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Countries</dt>
                        <dd className="text-body-sm text-neutral-900">
                            {campaign.countries.length === 0 ? 'All open countries' : campaign.countries.map((c) => c.code).join(', ')}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Who can do it</dt>
                        <dd className="text-body-sm text-neutral-900">
                            {campaign.workerAudienceLabel}
                            {campaign.minWorkerLevel > 0 ? `, level ${campaign.minWorkerLevel} and up` : ''}
                            {campaign.dailyLimit ? `, at most ${campaign.dailyLimit} a day` : ''}
                        </dd>
                    </div>
                </dl>

                <section className="space-y-2 rounded-lg border border-neutral-200 bg-white p-6">
                    <h2 className="text-h4 text-neutral-900">Instructions</h2>
                    <p className="text-body-sm whitespace-pre-line text-neutral-700">{campaign.instructions}</p>
                    <h3 className="text-label pt-2 text-neutral-900">Proof requested</h3>
                    <p className="text-body-sm whitespace-pre-line text-neutral-700">{campaign.proofInstructions}</p>
                    {campaign.taskUrl && <p className="text-body-sm break-all text-neutral-700">Link: {campaign.taskUrl}</p>}
                </section>

                {isOwnCampaign && (
                    <p className="text-body-sm text-neutral-600">This is your own campaign, so another staff member has to review it.</p>
                )}

                {canReview && !balanceCoversBudget && (
                    <p className="text-body-sm rounded-md border border-warning-border bg-warning-bg px-4 py-3 text-warning-text">
                        The advertiser's balance doesn't cover the budget. Deposits aren't built yet, so finance staff can top it up with an
                        administrative adjustment first.
                    </p>
                )}

                {canReview && !returning && (
                    <div className="flex gap-2">
                        <Button variant="success" isLoading={busy === 'approve'} disabled={!balanceCoversBudget} onClick={approve}>
                            Approve and reserve budget
                        </Button>
                        <Button variant="secondary" onClick={() => setReturning(true)}>
                            Send back
                        </Button>
                    </div>
                )}

                {canReview && returning && (
                    <form onSubmit={sendBack} className="max-w-lg space-y-2">
                        <label htmlFor="reason" className="text-label block text-neutral-700">
                            What should the advertiser change?
                        </label>
                        <textarea
                            id="reason"
                            required
                            minLength={3}
                            maxLength={1000}
                            rows={3}
                            value={reason}
                            onChange={(e) => setReason(e.target.value)}
                            className="focus-ring block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                        />
                        <div className="flex gap-2">
                            <Button type="submit" variant="danger" isLoading={busy === 'reject'}>
                                Send back
                            </Button>
                            <Button type="button" variant="ghost" onClick={() => setReturning(false)}>
                                Cancel
                            </Button>
                        </div>
                    </form>
                )}
            </div>
        </>
    );
}

AdminCampaignShow.layout = (page: ReactElement) => <AdminLayout pageTitle="Campaign">{page as ReactNode}</AdminLayout>;
