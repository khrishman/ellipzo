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
    usePage: () => ({ props: { errors: {} } }),
    router: { post: mockRouterPost, get: vi.fn() },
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

import PayoutQueue from './index';

const item = (overrides: Record<string, unknown> = {}) => ({
    id: '01jxyz',
    user: { id: 7, name: 'Sita Rai', email: 'sita@example.com' },
    methodLabel: 'eSewa',
    payoutMode: 'manual' as const,
    payoutCurrency: 'NPR',
    destination: '9812345678',
    amount: { atomic: '5000000', formatted: '5.00', currency: 'USD' },
    status: 'pending' as const,
    statusLabel: 'Waiting for review',
    requestedAt: '2026-12-27T04:00:00Z',
    paidAt: null,
    claimedBy: null,
    claimedAt: null,
    claimExpired: false,
    claimedByViewer: false,
    isViewersOwn: false,
    processedBy: null,
    reviewReason: null,
    heldForReview: false,
    reviewClearedBy: null,
    reference: null,
    payoutAmount: null,
    rejectionReason: null,
    ...overrides,
});

beforeEach(() => {
    mockPost.mockClear();
    mockRouterPost.mockClear();
});

describe('Payout queue', () => {
    it('offers Claim on a pending request', async () => {
        const user = userEvent.setup();
        render(<PayoutQueue withdrawals={[item()]} filter="open" filters={['open', 'all']} canProcess />);

        expect(screen.queryByRole('button', { name: /mark paid/i })).not.toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: /^claim$/i }));

        expect(mockRouterPost).toHaveBeenCalledWith('/admin/payouts/01jxyz/claim', {}, expect.any(Object));
    });

    it('asks for the reference and the NPR amount sent before marking paid', async () => {
        const user = userEvent.setup();
        render(
            <PayoutQueue
                withdrawals={[item({ status: 'processing', statusLabel: 'Being paid', claimedBy: 'Me', claimedByViewer: true })]}
                filter="open"
                filters={['open']}
                canProcess
            />,
        );

        await user.click(screen.getByRole('button', { name: /mark paid/i }));
        await user.type(screen.getByLabelText('Provider transaction reference'), 'ESW-1');
        await user.type(screen.getByLabelText('Amount actually sent (NPR)'), '667');
        await user.click(screen.getByRole('button', { name: /mark as paid/i }));

        expect(mockPost).toHaveBeenCalledWith('/admin/payouts/01jxyz/paid', { reference: 'ESW-1', payout_amount: '667' });
    });

    it('shows no actions to staff who can only view', () => {
        render(<PayoutQueue withdrawals={[item()]} filter="open" filters={['open']} canProcess={false} />);

        expect(screen.queryByRole('button', { name: /^claim$/i })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /reject/i })).not.toBeInTheDocument();
    });

    it("never offers actions on the viewer's own request", () => {
        render(<PayoutQueue withdrawals={[item({ isViewersOwn: true })]} filter="open" filters={['open']} canProcess />);

        expect(screen.queryByRole('button', { name: /^claim$/i })).not.toBeInTheDocument();
        expect(screen.getByText('This is your own request.')).toBeInTheDocument();
    });

    it('shows why a request is held and hides Mark paid until the hold is cleared', async () => {
        const user = userEvent.setup();
        render(
            <PayoutQueue
                withdrawals={[
                    item({
                        status: 'processing',
                        claimedByViewer: true,
                        heldForReview: true,
                        reviewReason: 'This eSewa account is also used by 1 other Ellipzo account.',
                    }),
                ]}
                filter="open"
                filters={['open']}
                canProcess
            />,
        );

        expect(screen.getByText(/Held for review: This eSewa account is also used by 1 other Ellipzo account\./)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /mark paid/i })).not.toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: /clear hold/i }));
        await user.type(screen.getByLabelText(/why it's fine to pay/i), 'Same family, checked by phone');
        await user.click(screen.getAllByRole('button', { name: /clear hold/i }).at(-1) as HTMLElement);

        expect(mockPost).toHaveBeenCalledWith('/admin/payouts/01jxyz/clear-review', { note: 'Same family, checked by phone' });
    });

    it('tells staff the network, address and amount after the fee for a crypto payout', async () => {
        const user = userEvent.setup();
        render(
            <PayoutQueue
                withdrawals={[
                    item({
                        methodLabel: 'USDT (TRC20)',
                        payoutCurrency: 'USDT',
                        destination: 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
                        amount: { atomic: '8000000', formatted: '8.00', currency: 'USD' },
                        fee: { atomic: '500000', formatted: '0.50', currency: 'USD' },
                        amountToSend: { atomic: '7500000', formatted: '7.50', currency: 'USD' },
                        networkLabel: 'TRON (TRC20)',
                        status: 'processing',
                        statusLabel: 'Being paid',
                        claimedBy: 'Me',
                        claimedByViewer: true,
                    }),
                ]}
                filter="open"
                filters={['open']}
                canProcess
            />,
        );

        await user.click(screen.getByRole('button', { name: /mark paid/i }));

        expect(screen.getByTestId('crypto-send')).toHaveTextContent('Send 7.50 USDT on TRON (TRC20) to:TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t');
        await user.type(screen.getByLabelText('Transaction hash'), 'ab'.repeat(32));
        await user.type(screen.getByLabelText('Amount actually sent (USDT)'), '7.5');
        await user.click(screen.getByRole('button', { name: /mark as paid/i }));

        expect(mockPost).toHaveBeenCalledWith('/admin/payouts/01jxyz/paid', { reference: 'ab'.repeat(32), payout_amount: '7.5' });
    });
});
