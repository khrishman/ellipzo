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

const nprMethod = {
    mode: 'manual' as const,
    payoutCurrency: 'NPR',
    network: null,
    networkLabel: null,
    destinationHint: null,
    minimum: null,
    fee: '0.000000',
    feeFreeFrom: null,
};

const usdtMethod = {
    key: 'usdt-trc20',
    label: 'USDT (TRC20)',
    mode: 'manual' as const,
    destinationLabel: 'USDT wallet address on TRON (TRC20)',
    payoutCurrency: 'USDT',
    network: 'trc20',
    networkLabel: 'TRON (TRC20)',
    destinationHint: 'Starts with T, 34 characters',
    minimum: '5.000000',
    fee: '0.500000',
    feeFreeFrom: '10.000000',
};

const baseProps = {
    balances: { available: money('42.50'), locked: money('0.00'), paid: money('10.00') },
    methods: [
        { ...nprMethod, key: 'esewa', label: 'eSewa', destinationLabel: 'eSewa ID (mobile number)' },
        { ...nprMethod, key: 'khalti', label: 'Khalti', destinationLabel: 'Khalti ID (mobile number)' },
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
                        fee: money('0.00'),
                        amountToSend: money('5.00'),
                        networkLabel: null,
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

    it('shows the network, address hint, minimum and fee for a crypto method', async () => {
        const user = userEvent.setup();
        render(<Withdrawals {...baseProps} methods={[...baseProps.methods, usdtMethod]} />);

        await user.selectOptions(screen.getByLabelText('Payout method'), 'usdt-trc20');

        expect(screen.getByTestId('network-notice')).toHaveTextContent('Network: TRON (TRC20)');
        expect(screen.getByText('Starts with T, 34 characters')).toBeInTheDocument();
        expect(screen.getByText(/Between 5 and 100 USD/)).toHaveTextContent('A fee of 0.5 USD is kept from withdrawals under 10 USD.');

        await user.type(screen.getByLabelText('USDT wallet address on TRON (TRC20)'), 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t');
        await user.type(screen.getByLabelText('Amount (USD)'), '8');
        await user.click(screen.getByRole('button', { name: /request withdrawal/i }));

        expect(mockPost).toHaveBeenCalledWith('/withdrawals', {
            method: 'usdt-trc20',
            destination: 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            amount: '8',
        });
    });

    it('shows the fee and the amount sent on a crypto withdrawal', () => {
        render(
            <Withdrawals
                {...baseProps}
                withdrawals={[
                    {
                        id: '01jcrypto',
                        methodLabel: 'USDT (TRC20)',
                        destination: 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
                        amount: money('8.00'),
                        fee: money('0.50'),
                        amountToSend: money('7.50'),
                        networkLabel: 'TRON (TRC20)',
                        status: 'paid',
                        statusLabel: 'Paid',
                        requestedAt: '2026-12-27T04:00:00Z',
                        paidAt: '2026-12-27T05:00:00Z',
                        reference: 'a'.repeat(64),
                        rejectionReason: null,
                        canCancel: false,
                    },
                ]}
            />,
        );

        expect(screen.getByText('Fee 0.50 USD, so 7.50 USD is sent')).toBeInTheDocument();
        expect(screen.getByText(/Transaction hash: a{64}/)).toBeInTheDocument();
    });
});
