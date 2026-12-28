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

import DepositQueue from './index';

const item = (overrides: Record<string, unknown> = {}) => ({
    id: '01jdep',
    user: { id: 7, name: 'Sita Rai', email: 'sita@example.com' },
    methodLabel: 'eSewa',
    mode: 'manual' as const,
    amount: '13350.00',
    currency: 'NPR',
    reference: 'ABC12345',
    status: 'pending' as const,
    statusLabel: 'Waiting for review',
    online: false,
    quotedRate: null,
    paymentExpiresAt: null,
    gatewayStatus: null,
    gatewayCheckedAt: null,
    gatewayTransactionId: null,
    reviewReason: null,
    canCheck: false,
    requestedAt: '2026-12-27T04:00:00Z',
    approvedAt: null,
    hasProof: false,
    proofUrl: null,
    claimedBy: null,
    claimedAt: null,
    claimExpired: false,
    claimedByViewer: false,
    isViewersOwn: false,
    processedBy: null,
    earlierRejections: 0,
    receivedAmount: null,
    exchangeRate: null,
    rateSource: null,
    credited: null,
    rejectionReason: null,
    ...overrides,
});

const baseProps = { filter: 'open', filters: ['open', 'approved', 'rejected', 'cancelled', 'all'], canProcess: true, defaultRate: '133.5000' };

beforeEach(() => {
    mockPost.mockClear();
    mockRouterPost.mockClear();
});

describe('Deposit queue', () => {
    it('lets staff claim a pending deposit', async () => {
        const user = userEvent.setup();
        render(<DepositQueue {...baseProps} deposits={[item()]} />);

        expect(screen.queryByRole('button', { name: 'Approve' })).not.toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Claim' }));

        expect(mockRouterPost).toHaveBeenCalledWith('/admin/deposits/01jdep/claim', {}, expect.any(Object));
    });

    it('approves a claimed deposit with the amount that arrived and the rate', async () => {
        const user = userEvent.setup();
        render(<DepositQueue {...baseProps} deposits={[item({ status: 'processing', claimedBy: 'You', claimedByViewer: true })]} />);

        await user.click(screen.getByRole('button', { name: 'Approve' }));
        const received = screen.getByLabelText('Amount that arrived (NPR)');
        expect(received).toHaveValue('13350.00');
        expect(screen.getByLabelText('Exchange rate (NPR per 1 USD)')).toHaveValue('133.5000');

        await user.clear(received);
        await user.type(received, '13300');
        await user.click(screen.getByRole('button', { name: /approve and add funds/i }));

        expect(mockPost).toHaveBeenCalledWith('/admin/deposits/01jdep/approve', { received_amount: '13300', exchange_rate: '133.5000' });
    });

    it('rejects a deposit with a reason', async () => {
        const user = userEvent.setup();
        render(<DepositQueue {...baseProps} deposits={[item()]} />);

        await user.click(screen.getByRole('button', { name: 'Reject' }));
        await user.type(screen.getByLabelText('Reason (the advertiser sees this)'), 'Not found in our wallet.');
        await user.click(screen.getByRole('button', { name: /reject deposit/i }));

        expect(mockPost).toHaveBeenCalledWith('/admin/deposits/01jdep/reject', { reason: 'Not found in our wallet.' });
    });

    it('shows an online payment handed to staff and asks the provider again', async () => {
        const user = userEvent.setup();
        render(
            <DepositQueue
                {...baseProps}
                deposits={[
                    item({
                        online: true,
                        mode: 'automatic',
                        reference: '01JORDER',
                        gatewayStatus: 'PENDING',
                        reviewReason: 'The provider had not confirmed this payment after 24 hours.',
                        canCheck: true,
                    }),
                ]}
            />,
        );

        expect(screen.getByText(/paid online, order 01JORDER/)).toBeInTheDocument();
        expect(screen.getByText(/eSewa says: PENDING/)).toBeInTheDocument();
        expect(screen.getByText(/had not confirmed this payment/)).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Check with eSewa' }));

        expect(mockRouterPost).toHaveBeenCalledWith('/admin/deposits/01jdep/check', {}, expect.any(Object));
    });

    it('approves an online payment at the rate the advertiser was quoted', async () => {
        const user = userEvent.setup();
        render(
            <DepositQueue
                {...baseProps}
                deposits={[item({ online: true, status: 'processing', claimedBy: 'You', claimedByViewer: true, quotedRate: '140.0000' })]}
            />,
        );

        await user.click(screen.getByRole('button', { name: 'Approve' }));

        expect(screen.getByLabelText('Exchange rate (NPR per 1 USD)')).toHaveValue('140.0000');
    });

    it('links the screenshot and warns about earlier rejections', () => {
        render(<DepositQueue {...baseProps} deposits={[item({ hasProof: true, proofUrl: '/admin/deposits/01jdep/proof', earlierRejections: 2 })]} />);

        expect(screen.getByRole('link', { name: 'View payment screenshot' })).toHaveAttribute('href', '/admin/deposits/01jdep/proof');
        expect(screen.getByText(/rejected 2 times before/)).toBeInTheDocument();
    });

    it("offers no actions on the viewer's own deposit or without deposits.approve", () => {
        const { rerender } = render(<DepositQueue {...baseProps} deposits={[item({ isViewersOwn: true })]} />);
        expect(screen.queryByRole('button', { name: 'Claim' })).not.toBeInTheDocument();
        expect(screen.getByText('This is your own deposit.')).toBeInTheDocument();

        rerender(<DepositQueue {...baseProps} canProcess={false} deposits={[item()]} />);
        expect(screen.queryByRole('button', { name: 'Claim' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Reject' })).not.toBeInTheDocument();
    });
});
