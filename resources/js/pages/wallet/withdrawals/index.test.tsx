import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { mockPost, mockRouterPost } = vi.hoisted(() => ({
    mockPost: vi.fn(),
    mockRouterPost: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { post: mockRouterPost },
    useForm: (initialData: Record<string, unknown>) => {
        const [data, setDataState] = useState(initialData);

        return {
            data,
            setData: (key: string, value: unknown) => setDataState((prev) => ({ ...prev, [key]: value })),
            post: (url: string) => mockPost(url, data),
            reset: () => setDataState(initialData),
            processing: false,
            errors: {},
        };
    },
}));

import Withdrawals from './index';

const money = (formatted: string) => ({ atomic: '0', formatted, currency: 'USD' });

const baseProps = {
    balances: { available: money('42.50'), locked: money('0.00'), paid: money('10.00') },
    methods: [
        { key: 'esewa', label: 'eSewa', mode: 'manual' as const, destinationLabel: 'eSewa ID (mobile number)', payoutCurrency: 'NPR' },
        { key: 'khalti', label: 'Khalti', mode: 'manual' as const, destinationLabel: 'Khalti ID (mobile number)', payoutCurrency: 'NPR' },
    ],
    limits: { minimum: '1.000000', maximumPerRequest: '100.000000', daily: '100.000000', rolling30Days: '500.000000', currency: 'USD' },
    canRequest: true,
    blockedReason: null,
    withdrawals: [],
};

beforeEach(() => {
    mockPost.mockClear();
    mockRouterPost.mockClear();
});

describe('Withdrawals page', () => {
    it('shows available, locked and paid balances', () => {
        render(<Withdrawals {...baseProps} />);

        expect(screen.getByText('Available')).toBeInTheDocument();
        expect(screen.getByText('42.50')).toBeInTheDocument();
        expect(screen.getByText('Paid out')).toBeInTheDocument();
    });

    it('submits the chosen method, destination and amount', async () => {
        const user = userEvent.setup();
        render(<Withdrawals {...baseProps} />);

        await user.selectOptions(screen.getByLabelText('Payout method'), 'khalti');
        await user.type(screen.getByLabelText('Khalti ID (mobile number)'), '9812345678');
        await user.type(screen.getByLabelText('Amount (USD)'), '20');
        await user.click(screen.getByRole('button', { name: /request withdrawal/i }));

        expect(mockPost).toHaveBeenCalledWith('/withdrawals', { method: 'khalti', destination: '9812345678', amount: '20' });
    });

    it('explains why the form is hidden when the user cannot withdraw', () => {
        render(<Withdrawals {...baseProps} canRequest={false} blockedReason="Withdrawals are not available in your country yet." />);

        expect(screen.queryByRole('button', { name: /request withdrawal/i })).not.toBeInTheDocument();
        expect(screen.getByText('Withdrawals are not available in your country yet.')).toBeInTheDocument();
    });

    it('lets the user cancel a pending withdrawal', async () => {
        const user = userEvent.setup();
        render(
            <Withdrawals
                {...baseProps}
                canRequest={false}
                blockedReason="You already have a withdrawal in progress."
                withdrawals={[
                    {
                        id: '01jabc',
                        methodLabel: 'eSewa',
                        destination: '9812345678',
                        amount: money('5.00'),
                        status: 'pending',
                        statusLabel: 'Waiting for review',
                        requestedAt: '2026-12-27T04:00:00Z',
                        paidAt: null,
                        reference: null,
                        rejectionReason: null,
                        canCancel: true,
                    },
                ]}
            />,
        );

        await user.click(screen.getByRole('button', { name: /cancel/i }));

        expect(mockRouterPost).toHaveBeenCalledWith('/withdrawals/01jabc/cancel', {}, expect.any(Object));
    });
});
