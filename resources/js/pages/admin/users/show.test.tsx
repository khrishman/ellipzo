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
    usePage: () => ({ url: '/admin/users/7', props: { auth: { permissions: [] }, errors: {} } }),
    router: { get: vi.fn() },
    useForm: (initialData: Record<string, unknown>) => {
        const [data, setDataState] = useState(initialData);

        return {
            data,
            setData: (key: string, value: unknown) => setDataState((prev) => ({ ...prev, [key]: value })),
            post: (url: string) => mockPost(url, data),
            processing: false,
            errors: {},
            reset: vi.fn(),
        };
    },
}));

import AdminUserShow, { type AdminUserShowProps } from './show';

const money = (formatted: string) => ({ atomic: '0', formatted, currency: 'USD' });

function props(overrides: Partial<AdminUserShowProps> = {}): AdminUserShowProps {
    return {
        user: {
            id: 7,
            name: 'Sita Rai',
            email: 'sita@example.com',
            username: 'sita',
            countryCode: 'NP',
            countryName: 'Nepal',
            status: 'active',
            statusLabel: 'Active',
            role: null,
            emailVerified: true,
            emailVerifiedAt: '2026-12-01T00:00:00Z',
            joinedAt: '2026-12-01T00:00:00Z',
            referralCode: 'ABC123',
            signInMethods: ['Email and password'],
            isSelf: false,
        },
        balances: [{ accountType: 'earning_available', label: 'Earning available', amount: money('3.00') }],
        transactions: [],
        withdrawals: [],
        deposits: [],
        campaigns: [],
        submissions: [],
        referral: { referredBy: null, referredCount: 0, commissionEarned: money('0.00') },
        tickets: [],
        audit: [],
        statusOptions: [
            { value: 'limited', label: 'Limited' },
            { value: 'suspended', label: 'Suspended' },
        ],
        adjustableAccounts: [
            { value: 'earning_available', label: 'Earning available' },
            { value: 'advertising_available', label: 'Advertising available' },
        ],
        can: { changeStatus: true, adjustBalance: true, viewLedger: true, moderateCampaigns: true, viewSupport: true, manageStaff: true },
        ...overrides,
    };
}

describe('AdminUserShow', () => {
    beforeEach(() => mockPost.mockReset());

    it('shows the balances and both staff forms when allowed', () => {
        render(<AdminUserShow {...props()} />);

        expect(screen.getByRole('heading', { name: 'Sita Rai' })).toBeInTheDocument();
        expect(screen.getByText('3.00 USD')).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Change account status' })).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Adjust balance' })).toBeInTheDocument();
    });

    it('hides the forms without permission and on your own account', () => {
        const { rerender } = render(
            <AdminUserShow
                {...props({
                    can: {
                        changeStatus: false,
                        adjustBalance: false,
                        viewLedger: false,
                        moderateCampaigns: false,
                        viewSupport: false,
                        manageStaff: false,
                    },
                })}
            />,
        );
        expect(screen.queryByRole('heading', { name: 'Adjust balance' })).not.toBeInTheDocument();

        rerender(
            <AdminUserShow
                {...props({ user: { ...props().user, isSelf: true }, can: { ...props().can, changeStatus: false, adjustBalance: false } })}
            />,
        );
        expect(screen.getByText(/this is your own account/i)).toBeInTheDocument();
    });

    it('asks for confirmation before posting an adjustment, with a fresh idempotency key', async () => {
        const user = userEvent.setup();
        render(<AdminUserShow {...props()} />);

        await user.type(screen.getByLabelText('Amount (USD)'), '2.50');
        await user.type(screen.getByLabelText('Reason (staff only)', { selector: 'input' }), 'Missing reward for task.');
        await user.click(screen.getByRole('button', { name: 'Review adjustment' }));

        expect(mockPost).not.toHaveBeenCalled();
        expect(screen.getByText(/add \$2.50 to earning available\?/i)).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Post adjustment' }));

        expect(mockPost).toHaveBeenCalledWith(
            '/admin/users/7/adjust-balance',
            expect.objectContaining({
                account: 'earning_available',
                direction: 'increase',
                amount: '2.50',
                idempotency_key: expect.stringMatching(/^[0-9a-f-]{36}$/),
            }),
        );
    });
});
