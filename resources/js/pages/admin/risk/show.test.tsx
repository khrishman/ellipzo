import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { mockPost } = vi.hoisted(() => ({ mockPost: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...props }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
    usePage: () => ({ url: '/admin/risk/users/7', props: { auth: { permissions: [] }, errors: {} } }),
    useForm: (initialData: Record<string, unknown>) => {
        const [data, setDataState] = useState(initialData);

        return {
            data,
            setData: (key: string, value: unknown) => setDataState((prev) => ({ ...prev, [key]: value })),
            post: (url: string) => mockPost(url, data),
            processing: false,
            errors: {},
        };
    },
}));

import type { RiskFlagRow } from '@/types/risk';

import AdminRiskShow, { type AdminRiskShowProps } from './show';

const flag = (overrides: Partial<RiskFlagRow> = {}): RiskFlagRow => ({
    id: 3,
    userId: 7,
    user: null,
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
    ...overrides,
});

function props(overrides: Partial<AdminRiskShowProps> = {}): AdminRiskShowProps {
    return {
        user: {
            id: 7,
            name: 'Sita Rai',
            email: 'sita@example.com',
            status: 'active',
            countryCode: 'NP',
            joinedAt: '2026-12-01T00:00:00Z',
            twoFactorEnabled: false,
        },
        flags: [flag(), flag({ id: 2, status: 'cleared', statusLabel: 'Cleared', reviewedBy: 'Admin', reviewNote: 'Family laptop' })],
        linkedAccounts: [{ id: 9, name: 'Hari Rai', email: 'hari@example.com', status: 'active', openFlags: 1, via: ['Shared device'] }],
        signals: [
            {
                id: 1,
                event: 'login',
                eventLabel: 'Logged in',
                ipAddress: '203.0.113.10',
                ipCountry: 'NP',
                device: 'abcd1234',
                fingerprint: null,
                userAgent: 'Mozilla/5.0',
                proxyReason: null,
                at: '2027-01-02T02:00:00Z',
            },
        ],
        openWithdrawal: { id: 'w1', amount: { atomic: '0', formatted: '5.00', currency: 'USD' }, held: true, heldByFlags: true, reviewReason: 'x' },
        checks: { recording: true, proxy: 'off', geoip: 'off', holdsFor: ['Shared device'], retentionDays: 180 },
        can: { review: true, viewUser: true, viewPayouts: true },
        ...overrides,
    };
}

beforeEach(() => mockPost.mockClear());

describe('Admin risk account page', () => {
    it('shows open and reviewed flags, linked accounts and where the account was used', () => {
        render(<AdminRiskShow {...props()} />);

        expect(screen.getByRole('heading', { name: 'Sita Rai' })).toBeInTheDocument();
        expect(screen.getByText(/Paused by the flags below/)).toBeInTheDocument();
        expect(
            screen.getByText('Used the same browser or device as 1 other account.', { selector: 'p.text-body-sm.mt-1.text-neutral-700' }),
        ).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Hari Rai' })).toHaveAttribute('href', '/admin/risk/users/9');
        expect(screen.getByText(/Family laptop/)).toBeInTheDocument();
        expect(screen.getByText('203.0.113.10')).toBeInTheDocument();
        expect(screen.getByText('abcd1234')).toBeInTheDocument();
    });

    it('clears or confirms a flag with the staff note', async () => {
        const user = userEvent.setup();
        render(<AdminRiskShow {...props()} />);

        await user.type(screen.getByLabelText('What did you check?'), 'Brothers, one laptop');
        await user.click(screen.getByRole('button', { name: 'Clear flag' }));
        expect(mockPost).toHaveBeenCalledWith('/admin/risk/flags/3/clear', { note: 'Brothers, one laptop' });

        await user.click(screen.getByRole('button', { name: 'Confirm flag' }));
        expect(mockPost).toHaveBeenLastCalledWith('/admin/risk/flags/3/confirm', { note: 'Brothers, one laptop' });
    });

    it('hides the review form when the viewer cannot review this account', () => {
        render(<AdminRiskShow {...props({ can: { review: false, viewUser: false, viewPayouts: false } })} />);

        expect(screen.queryByRole('button', { name: 'Clear flag' })).not.toBeInTheDocument();
        expect(screen.getByText("You can't review flags on this account.")).toBeInTheDocument();
    });
});
