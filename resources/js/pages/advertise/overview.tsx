import { Head, Link } from '@inertiajs/react';
import { CheckCircle2, Circle } from 'lucide-react';
import type { ReactElement, ReactNode } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate, formatMoney } from '@/lib/format';
import type { CampaignStatus, CampaignSummary, MoneyAmount } from '@/types/campaigns';

export interface ReadinessStep {
    key: string;
    label: string;
    done: boolean;
    hint: string | null;
    href: string | null;
    localHint: string | null;
}

interface OverviewProps {
    balances: { available: MoneyAmount; reserved: MoneyAmount };
    counts: Record<CampaignStatus, number>;
    pendingReviews: number;
    recentCampaigns: CampaignSummary[];
    readiness: { canAdvertise: boolean; canAddFunds: boolean; steps: ReadinessStep[] };
}

const STEP_ACTION: Record<string, string> = {
    profile: 'Update profile',
    terms: 'Review and accept',
};

export default function AdvertiseOverview({ balances, counts, pendingReviews, recentCampaigns, readiness }: OverviewProps) {
    const ready = readiness.canAdvertise && readiness.canAddFunds;

    return (
        <>
            <Head title="Advertise" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div className="space-y-2">
                        <h1 className="text-h1 text-neutral-900">Advertise</h1>
                        <p className="text-body text-neutral-600">Add funds, set up a task for people to do, and review what they send back.</p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {readiness.canAddFunds && (
                            <Button asChild variant="secondary">
                                <Link href="/advertise/funds">Add funds</Link>
                            </Button>
                        )}
                        {readiness.canAdvertise && (
                            <Button asChild>
                                <Link href="/advertise/campaigns/create">Create campaign</Link>
                            </Button>
                        )}
                    </div>
                </div>

                {!ready && (
                    <section className="rounded-lg border border-neutral-200 bg-white p-6" aria-labelledby="readiness-heading">
                        <h2 id="readiness-heading" className="text-h4 text-neutral-900">
                            Before you can advertise
                        </h2>
                        <ul className="mt-4 space-y-3">
                            {readiness.steps.map((step) => (
                                <li key={step.key} className="flex gap-3" data-testid={`step-${step.key}`}>
                                    {step.done ? (
                                        <CheckCircle2 className="mt-0.5 size-5 shrink-0 text-success-600" aria-label="Done" />
                                    ) : (
                                        <Circle className="mt-0.5 size-5 shrink-0 text-neutral-400" aria-label="Not done yet" />
                                    )}
                                    <div className="space-y-1">
                                        <p className={step.done ? 'text-body-sm text-neutral-500' : 'text-body-sm font-medium text-neutral-900'}>
                                            {step.label}
                                        </p>
                                        {step.hint && <p className="text-body-sm text-neutral-600">{step.hint}</p>}
                                        {step.href && (
                                            <Link href={step.href} className="focus-ring text-body-sm font-medium text-brand-700 hover:underline">
                                                {STEP_ACTION[step.key] ?? 'Fix this'}
                                            </Link>
                                        )}
                                        {step.localHint && (
                                            <p className="text-caption rounded-md border border-warning-border bg-warning-bg px-2 py-1 text-warning-text">
                                                Local setup: <code>{step.localHint}</code>
                                            </p>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3" role="group" aria-label="Advertising summary">
                    <div className="rounded-lg border border-neutral-200 bg-white p-4">
                        <p className="text-caption text-neutral-500">Advertising balance</p>
                        <p className="text-h4 mt-1 text-neutral-900">{formatMoney(balances.available)}</p>
                        <Link
                            href="/advertise/funds"
                            className="focus-ring text-caption mt-1 inline-block font-medium text-brand-700 hover:underline"
                        >
                            Funds and deposits
                        </Link>
                    </div>
                    <div className="rounded-lg border border-neutral-200 bg-white p-4">
                        <p className="text-caption text-neutral-500">Reserved for campaigns</p>
                        <p className="text-h4 mt-1 text-neutral-900">{formatMoney(balances.reserved)}</p>
                        <p className="text-caption mt-1 text-neutral-500">
                            {counts.active} active &middot; {counts.paused} paused &middot; {counts.pending_review} waiting for review
                        </p>
                    </div>
                    <div className="rounded-lg border border-neutral-200 bg-white p-4">
                        <p className="text-caption text-neutral-500">Submissions to review</p>
                        <p className="text-h4 mt-1 text-neutral-900">{pendingReviews}</p>
                        <Link
                            href="/advertise/reviews"
                            className="focus-ring text-caption mt-1 inline-block font-medium text-brand-700 hover:underline"
                        >
                            Review submissions
                        </Link>
                    </div>
                </div>

                <section className="space-y-3" aria-labelledby="recent-heading">
                    <div className="flex items-center justify-between gap-4">
                        <h2 id="recent-heading" className="text-h4 text-neutral-900">
                            Recent campaigns
                        </h2>
                        <Link href="/advertise/campaigns" className="focus-ring text-body-sm font-medium text-brand-700 hover:underline">
                            All campaigns
                        </Link>
                    </div>

                    {recentCampaigns.length === 0 ? (
                        <p className="text-body-sm text-neutral-500">You haven&apos;t created a campaign yet.</p>
                    ) : (
                        <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                            {recentCampaigns.map((campaign) => (
                                <li key={campaign.id}>
                                    <Link
                                        href={`/advertise/campaigns/${campaign.id}`}
                                        className="focus-ring flex flex-wrap items-start justify-between gap-3 p-4 hover:bg-neutral-50"
                                    >
                                        <div className="space-y-1">
                                            <p className="text-body font-medium text-neutral-900">{campaign.title}</p>
                                            <p className="text-body-sm text-neutral-600">
                                                {formatMoney(campaign.reward)} each &middot; {campaign.approvedCount} of {campaign.slots} approved
                                                {campaign.pendingCount > 0 && <> &middot; {campaign.pendingCount} to review</>}
                                            </p>
                                            <p className="text-caption text-neutral-500">Created {formatDate(campaign.createdAt)}</p>
                                        </div>
                                        <StatusPill status={campaign.status} label={campaign.statusLabel} />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}

AdvertiseOverview.layout = (page: ReactElement) => <AppLayout pageTitle="Advertise">{page as ReactNode}</AppLayout>;
