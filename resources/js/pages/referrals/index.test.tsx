import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
}));

import Referrals from './index';

const money = (formatted: string) => ({ atomic: '0', formatted, currency: 'USD' });

const baseProps = {
    enabled: true,
    code: 'ABCD2345',
    link: 'https://ellipzo.test/r/ABCD2345',
    commissionPercent: '5',
    commissionDays: 365,
    totals: { joined: 0, earning: 0, earned: money('0.00') },
    referrals: [],
};

describe('Referrals page', () => {
    it('shows the invite link and the terms', () => {
        render(<Referrals {...baseProps} />);

        expect(screen.getByLabelText('Invite link')).toHaveValue('https://ellipzo.test/r/ABCD2345');
        expect(screen.getByText(/You get 5% of what they earn from approved tasks/)).toBeInTheDocument();
        expect(screen.getByText(/for their first year/)).toBeInTheDocument();
        expect(screen.getByText('Nobody has joined with your link yet.')).toBeInTheDocument();
    });

    it('copies the link', async () => {
        const user = userEvent.setup();
        const writeText = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValue();
        render(<Referrals {...baseProps} />);

        await user.click(screen.getByRole('button', { name: 'Copy link' }));

        expect(writeText).toHaveBeenCalledWith('https://ellipzo.test/r/ABCD2345');
        expect(await screen.findByRole('button', { name: 'Copied' })).toBeInTheDocument();
    });

    it('lists friends with what each earned', () => {
        render(
            <Referrals
                {...baseProps}
                totals={{ joined: 2, earning: 1, earned: money('0.05') }}
                referrals={[
                    {
                        id: '1',
                        name: 'Sita S.',
                        joinedAt: '2026-12-01T10:00:00+00:00',
                        commissionPercent: '5',
                        commissionEndsAt: '2027-12-01T10:00:00+00:00',
                        earned: money('0.05'),
                        status: 'earning',
                        statusLabel: 'Earning',
                    },
                    {
                        id: '2',
                        name: 'Hari K.',
                        joinedAt: '2026-12-02T10:00:00+00:00',
                        commissionPercent: '5',
                        commissionEndsAt: null,
                        earned: money('0.00'),
                        status: 'disqualified',
                        statusLabel: 'Shares a payout account with you',
                    },
                ]}
            />,
        );

        expect(screen.getByText('Sita S.')).toBeInTheDocument();
        expect(screen.getByText('Shares a payout account with you')).toBeInTheDocument();
        expect(screen.getByText('0.05 USD')).toBeInTheDocument();
        expect(screen.getByText(/you earned 0.05 USD/)).toBeInTheDocument();
    });

    it('says so when referrals are not open', () => {
        render(<Referrals {...baseProps} enabled={false} code={null} link={null} />);

        expect(screen.getByRole('status')).toHaveTextContent("Referrals aren't open on your account right now.");
        expect(screen.queryByLabelText('Invite link')).not.toBeInTheDocument();
    });
});
