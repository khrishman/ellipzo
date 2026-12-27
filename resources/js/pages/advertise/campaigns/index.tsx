import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate, formatMoney } from '@/lib/format';
import type { CampaignSummary, MoneyAmount } from '@/types/campaigns';

interface CampaignsProps {
    balances: { available: MoneyAmount; reserved: MoneyAmount };
    blockedReason: string | null;
    campaigns: CampaignSummary[];
}

export default function Campaigns({ balances, blockedReason, campaigns }: CampaignsProps) {
    return (
        <>
            <Head title="My campaigns" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div className="space-y-2">
                        <h1 className="text-h1 text-neutral-900">My campaigns</h1>
                        <p className="text-body text-neutral-600">Set up a task, and we check it before it goes live.</p>
                    </div>
                    {!blockedReason && (
                        <Button asChild>
                            <Link href="/advertise/campaigns/create">Create campaign</Link>
                        </Button>
                    )}
                </div>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2" role="group" aria-label="Advertising balances">
                    <div className="rounded-lg border border-neutral-200 bg-white p-4">
                        <p className="text-caption text-neutral-500">Advertising balance</p>
                        <p className="text-h4 mt-1 text-neutral-900">{formatMoney(balances.available)}</p>
                        <p className="text-caption mt-1 text-neutral-500">Used to fund a campaign when it's approved.</p>
                    </div>
                    <div className="rounded-lg border border-neutral-200 bg-white p-4">
                        <p className="text-caption text-neutral-500">Reserved for campaigns</p>
                        <p className="text-h4 mt-1 text-neutral-900">{formatMoney(balances.reserved)}</p>
                        <p className="text-caption mt-1 text-neutral-500">
                            Set aside for rewards. Unused budget comes back when a campaign finishes.
                        </p>
                    </div>
                </div>

                {blockedReason && (
                    <p className="text-body max-w-lg rounded-lg border border-neutral-200 bg-white p-6 text-neutral-600">{blockedReason}</p>
                )}

                {campaigns.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">You haven't created a campaign yet.</p>
                ) : (
                    <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                        {campaigns.map((campaign) => (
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
            </div>
        </>
    );
}

Campaigns.layout = (page: ReactElement) => <AppLayout pageTitle="My campaigns">{page as ReactNode}</AppLayout>;
