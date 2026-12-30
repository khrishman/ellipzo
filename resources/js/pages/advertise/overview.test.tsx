import { render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...props }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
}));

import type { CampaignSummary } from '@/types/campaigns';

import AdvertiseOverview, { type ReadinessStep } from './overview';

const money = (formatted: string) => ({ atomic: '0', formatted, currency: 'USD' });

const step = (key: string, done: boolean, extra: Partial<ReadinessStep> = {}): ReadinessStep => ({
    key,
    label: `Step ${key}`,
    done,
    hint: null,
    href: null,
    localHint: null,
    ...extra,
});

const campaign: CampaignSummary = {
    id: 'c1',
    title: 'Follow our page',
    status: 'active',
    statusLabel: 'Active',
    reward: money('0.10'),
    workerReward: money('0.10'),
    platformFee: money('0.01'),
    platformFeePercent: '10.00',
    platformFeeMode: 'on_top',
    costPerTask: money('0.11'),
    budget: money('1.10'),
    spent: money('0.00'),
    slots: 10,
    slotsClaimed: 1,
    approvedCount: 0,
    pendingCount: 1,
    startsAt: null,
    endsAt: null,
    createdAt: '2026-12-30T02:30:21+00:00',
};

const baseProps = {
    balances: { available: money('8.90'), reserved: money('1.10') },
    counts: { draft: 0, pending_review: 0, active: 1, paused: 0, finished: 0 },
    pendingReviews: 1,
    recentCampaigns: [campaign],
    readiness: { canAdvertise: true, canAddFunds: true, steps: [step('profile', true), step('advertising', true)] },
};

describe('Advertise overview', () => {
    it('shows balances, the review count, recent campaigns and the main actions when everything is ready', () => {
        render(<AdvertiseOverview {...baseProps} />);

        expect(screen.getByText('8.90 USD')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Create campaign' })).toHaveAttribute('href', '/advertise/campaigns/create');
        expect(screen.getByRole('link', { name: 'Add funds' })).toHaveAttribute('href', '/advertise/funds');
        expect(screen.getByRole('link', { name: /Follow our page/ })).toHaveAttribute('href', '/advertise/campaigns/c1');
        expect(screen.getByRole('link', { name: 'Review submissions' })).toHaveAttribute('href', '/advertise/reviews');
        expect(screen.queryByText('Before you can advertise')).not.toBeInTheDocument();
    });

    it('lists what is still missing, with a link for steps the user can fix and a local setup hint where given', () => {
        render(
            <AdvertiseOverview
                {...baseProps}
                recentCampaigns={[]}
                readiness={{
                    canAdvertise: false,
                    canAddFunds: false,
                    steps: [
                        step('profile', false, { href: '/settings/profile', hint: 'We need both.' }),
                        step('advertising', false, {
                            hint: "Advertising isn't open in Nepal yet.",
                            localHint: 'Run php artisan country:enable NP to open it on this computer.',
                        }),
                    ],
                }}
            />,
        );

        expect(screen.getByText('Before you can advertise')).toBeInTheDocument();
        expect(within(screen.getByTestId('step-profile')).getByRole('link', { name: 'Update profile' })).toHaveAttribute('href', '/settings/profile');
        expect(within(screen.getByTestId('step-advertising')).queryByRole('link')).not.toBeInTheDocument();
        expect(screen.getByText(/php artisan country:enable NP/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Create campaign' })).not.toBeInTheDocument();
        expect(screen.getByText(/haven't created a campaign yet/)).toBeInTheDocument();
    });
});
