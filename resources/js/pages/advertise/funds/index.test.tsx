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
            post: (url: string, options: unknown) => mockPost(url, data, options),
            reset: () => setDataState(initialData),
            processing: false,
            errors: {},
        };
    },
}));

import Funds from './index';

const money = (formatted: string) => ({ atomic: '0', formatted, currency: 'USD' });

const baseProps = {
    balances: { available: money('42.50'), reserved: money('10.00') },
    methods: [
        {
            key: 'esewa',
            label: 'eSewa',
            manual: true,
            online: false,
            currency: 'NPR',
            account: '9800000001',
            accountName: 'Ellipzo',
            referenceLabel: 'eSewa transaction ID',
        },
        {
            key: 'khalti',
            label: 'Khalti',
            manual: true,
            online: false,
            currency: 'NPR',
            account: '9800000002',
            accountName: 'Ellipzo',
            referenceLabel: 'Khalti transaction ID',
        },
    ],
    limits: { minimum: '500.00', maximumPerRequest: '100000.00', maxOpenPerUser: 3 },
    maxProofKilobytes: 5120,
    canRequest: true,
    blockedReason: null,
    deposits: [],
    quotedRate: '133.5000',
    returnStatus: null,
};

const onlineMethods = [
    { ...baseProps.methods[0], online: true },
    { ...baseProps.methods[1], online: true, manual: false, account: null },
];

const depositItem = (overrides: Record<string, unknown> = {}) => ({
    id: '01jdep',
    methodLabel: 'eSewa',
    amount: '13350.00',
    currency: 'NPR',
    reference: 'ABC12345',
    status: 'pending' as const,
    statusLabel: 'Waiting for review',
    requestedAt: '2026-12-27T04:00:00Z',
    approvedAt: null,
    receivedAmount: null,
    exchangeRate: null,
    credited: null,
    rejectionReason: null,
    canCancel: true,
    online: false,
    quotedRate: null,
    paymentExpiresAt: null,
    canCheck: false,
    payUrl: null,
    ...overrides,
});

beforeEach(() => {
    mockPost.mockClear();
    mockRouterPost.mockClear();
});

describe('Funds page', () => {
    it('shows the advertising balances and where to send the money', async () => {
        const user = userEvent.setup();
        render(<Funds {...baseProps} />);

        expect(screen.getByText('42.50')).toBeInTheDocument();
        expect(screen.getByText('9800000001')).toBeInTheDocument();

        await user.selectOptions(screen.getByLabelText('Pay with'), 'khalti');
        expect(screen.getByText('9800000002')).toBeInTheDocument();
        expect(screen.getByLabelText('Khalti transaction ID')).toBeInTheDocument();
    });

    it('submits the method, amount, transaction ID and screenshot as form data', async () => {
        const user = userEvent.setup();
        render(<Funds {...baseProps} />);

        const file = new File(['png'], 'proof.png', { type: 'image/png' });
        await user.type(screen.getByLabelText('Amount you sent (NPR)'), '5000');
        await user.type(screen.getByLabelText('eSewa transaction ID'), 'ABC12345');
        await user.upload(screen.getByLabelText('Payment screenshot (optional)'), file);
        await user.click(screen.getByRole('button', { name: /send for review/i }));

        expect(mockPost).toHaveBeenCalledWith(
            '/advertise/funds/deposits',
            { method: 'esewa', amount: '5000', reference: 'ABC12345', proof: file },
            expect.objectContaining({ forceFormData: true }),
        );
    });

    it('explains why the form is hidden when the advertiser cannot add funds', () => {
        render(<Funds {...baseProps} canRequest={false} blockedReason="Adding funds is not available in your country yet." />);

        expect(screen.queryByRole('button', { name: /send for review/i })).not.toBeInTheDocument();
        expect(screen.getByText('Adding funds is not available in your country yet.')).toBeInTheDocument();
    });

    it('lets the advertiser cancel a pending deposit', async () => {
        const user = userEvent.setup();
        render(<Funds {...baseProps} deposits={[depositItem()]} />);

        await user.click(screen.getByRole('button', { name: 'Cancel' }));

        expect(mockRouterPost).toHaveBeenCalledWith('/advertise/funds/deposits/01jdep/cancel', {}, expect.any(Object));
    });

    it('shows what an approved deposit added and why a deposit was rejected', () => {
        render(
            <Funds
                {...baseProps}
                deposits={[
                    depositItem({
                        id: 'a',
                        status: 'approved',
                        statusLabel: 'Added to balance',
                        canCancel: false,
                        credited: money('100.00'),
                        receivedAmount: '13350.00',
                        exchangeRate: '133.5000',
                    }),
                    depositItem({
                        id: 'b',
                        status: 'rejected',
                        statusLabel: 'Rejected',
                        canCancel: false,
                        rejectionReason: 'Not found in our wallet.',
                    }),
                ]}
            />,
        );

        expect(screen.getByText(/Added 100\.00 USD for 13350\.00 NPR at 133\.5000 NPR per USD/)).toBeInTheDocument();
        expect(screen.getByText('Reason: Not found in our wallet.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Cancel' })).not.toBeInTheDocument();
    });

    it('pays online with the method and a whole-rupee amount, and shows the USD it buys', async () => {
        const user = userEvent.setup();
        render(<Funds {...baseProps} methods={onlineMethods} />);

        await user.type(screen.getByLabelText('Amount to pay (NPR)'), '1335');
        expect(screen.getByText("You'll get 10.00 USD in your advertising balance.")).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Pay with eSewa' }));

        expect(mockPost).toHaveBeenCalledWith('/advertise/funds/online', { method: 'esewa', amount: '1335' }, expect.any(Object));
        expect(screen.getByText('Or send it to our wallet yourself')).toBeInTheDocument();
    });

    it('offers only online payment for a method with no manual account', async () => {
        const user = userEvent.setup();
        render(<Funds {...baseProps} methods={onlineMethods} />);

        await user.selectOptions(screen.getByLabelText('Pay with'), 'khalti');

        expect(screen.getByRole('button', { name: 'Pay with Khalti' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /send for review/i })).not.toBeInTheDocument();
    });

    it('lets the advertiser continue or check an online payment that is still waiting', async () => {
        const user = userEvent.setup();
        render(
            <Funds
                {...baseProps}
                returnStatus="deposit-waiting"
                deposits={[
                    depositItem({
                        online: true,
                        status: 'awaiting_payment',
                        statusLabel: 'Waiting for payment',
                        reference: '01JORDER',
                        quotedRate: '133.5000',
                        canCancel: false,
                        canCheck: true,
                        payUrl: '/advertise/funds/deposits/01jdep/pay',
                    }),
                ]}
            />,
        );

        expect(screen.getByText(/waiting for the payment to be confirmed/)).toBeInTheDocument();
        expect(screen.getByText(/Paid online · order 01JORDER/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Continue payment' })).toHaveAttribute('href', '/advertise/funds/deposits/01jdep/pay');
        expect(screen.queryByRole('button', { name: 'Cancel' })).not.toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Check payment' }));

        expect(mockRouterPost).toHaveBeenCalledWith('/advertise/funds/deposits/01jdep/check', {}, expect.any(Object));
    });
});
