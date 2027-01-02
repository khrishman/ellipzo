import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

const { mockGet } = vi.hoisted(() => ({ mockGet: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...props }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
    router: { get: mockGet },
}));

import AdminRiskIndex, { type AdminRiskIndexProps } from './index';

const baseProps: AdminRiskIndexProps = {
    flags: [
        {
            id: 1,
            userId: 7,
            user: { id: 7, name: 'Sita Rai', email: 'sita@example.com', status: 'active' },
            kind: 'shared_device',
            kindLabel: 'Shared device',
            status: 'open',
            statusLabel: 'Needs review',
            summary: 'Used the same browser or device as 1 other account.',
            linkedCount: 1,
            holdsWithdrawals: true,
            ipAddress: null,
            detectedAt: '2027-01-02T01:00:00Z',
            lastSeenAt: '2027-01-02T02:00:00Z',
            reviewedBy: null,
            reviewedAt: null,
            reviewNote: null,
        },
    ],
    pagination: { currentPage: 1, lastPage: 1, total: 1, previousUrl: null, nextUrl: null },
    totals: { open: 1, holding: 1, accounts: 1 },
    filters: { status: 'open', kind: '' },
    statusFilters: ['open', 'cleared', 'confirmed', 'all'],
    kindOptions: [
        { value: 'shared_device', label: 'Shared device' },
        { value: 'proxy', label: 'VPN or proxy' },
    ],
    checks: { recording: true, proxy: 'off', geoip: 'header', holdsFor: ['Shared device'], retentionDays: 180 },
};

describe('Admin risk list', () => {
    it('lists flags with a link to the account and says which checks are on', () => {
        render(<AdminRiskIndex {...baseProps} />);

        expect(screen.getByRole('link', { name: 'Sita Rai' })).toHaveAttribute('href', '/admin/risk/users/7');
        expect(screen.getByText('Pauses withdrawals')).toBeInTheDocument();
        expect(screen.getByText(/VPN\/proxy check: off/)).toBeInTheDocument();
        expect(screen.getByText(/IP country check:\s+on \(CDN header\)/)).toBeInTheDocument();
    });

    it('filters by status and kind', async () => {
        const user = userEvent.setup();
        render(<AdminRiskIndex {...baseProps} />);

        await user.click(screen.getByRole('button', { name: 'Cleared' }));
        expect(mockGet).toHaveBeenCalledWith('/admin/risk', { status: 'cleared' }, expect.anything());

        await user.selectOptions(screen.getByLabelText('Kind'), 'proxy');
        expect(mockGet).toHaveBeenLastCalledWith('/admin/risk', { kind: 'proxy' }, expect.anything());
    });
});
