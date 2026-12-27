import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import AdminLayout from '@/layouts/admin-layout';
import { cn } from '@/lib/utils';
import { formatDate, formatMoney } from '@/lib/format';
import type { CampaignSummary } from '@/types/campaigns';

interface AdminCampaign extends CampaignSummary {
    advertiser: { name: string | null; email: string | null };
}

interface AdminCampaignsProps {
    campaigns: AdminCampaign[];
    filter: string;
    filters: string[];
    statusLabels: Record<string, string>;
}

export default function AdminCampaigns({ campaigns, filter, filters, statusLabels }: AdminCampaignsProps) {
    return (
        <>
            <Head title="Campaigns" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Campaigns</h1>
                    <p className="text-body text-neutral-600">
                        Check new campaigns before they go live. Approving reserves the budget from the advertiser's balance.
                    </p>
                </div>

                <nav className="flex flex-wrap gap-2" aria-label="Filter campaigns">
                    {filters.map((value) => (
                        <Link
                            key={value}
                            href={`/admin/campaigns?status=${value}`}
                            aria-current={value === filter ? 'page' : undefined}
                            className={cn(
                                'focus-ring text-body-sm rounded-full border px-3 py-1',
                                value === filter ? 'border-brand-600 bg-brand-50 text-brand-700' : 'border-neutral-300 text-neutral-700',
                            )}
                        >
                            {value === 'all' ? 'All' : (statusLabels[value] ?? value)}
                        </Link>
                    ))}
                </nav>

                {campaigns.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">No campaigns here.</p>
                ) : (
                    <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                        {campaigns.map((campaign) => (
                            <li key={campaign.id}>
                                <Link
                                    href={`/admin/campaigns/${campaign.id}`}
                                    className="focus-ring flex flex-wrap items-start justify-between gap-3 p-4 hover:bg-neutral-50"
                                >
                                    <div className="space-y-1">
                                        <p className="text-body font-medium text-neutral-900">{campaign.title}</p>
                                        <p className="text-body-sm text-neutral-600">
                                            {campaign.advertiser.name} ({campaign.advertiser.email}) &middot; {formatMoney(campaign.reward)} x{' '}
                                            {campaign.slots} = {formatMoney(campaign.budget)}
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

AdminCampaigns.layout = (page: ReactElement) => <AdminLayout pageTitle="Campaigns">{page as ReactNode}</AdminLayout>;
