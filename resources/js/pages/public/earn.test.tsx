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

import type { PublicEarnFacts } from '@/types/public';

import Earn from './earn';

const usd = (formatted: string) => ({ atomic: '0', formatted, currency: 'USD' });

const FACTS: PublicEarnFacts = {
    holdDays: 7,
    newAccountHoldDays: 14,
    newAccountAgeDays: 30,
    reviewDays: 3,
    minimumWithdrawal: usd('1.00'),
    referralPercent: '5',
    payoutMethods: [
        { label: 'eSewa', kind: 'wallet', countries: ['NP'], exceptCountries: [], minimum: usd('1.00'), fee: null, feeFreeFrom: null },
        {
            label: 'USDT (TRC20)',
            kind: 'crypto',
            countries: [],
            exceptCountries: ['NP'],
            minimum: usd('5.00'),
            fee: usd('0.50'),
            feeFreeFrom: usd('10.00'),
        },
    ],
};

describe('Public earn page', () => {
    it('explains earning with the site’s real numbers instead of a placeholder', () => {
        render(<Earn {...FACTS} />);

        expect(screen.queryByText(/being built/i)).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Create an account' })).toHaveAttribute('href', '/register');
        expect(screen.getByText(/usually 3 days/)).toBeInTheDocument();
        expect(screen.getByText(/held for 7 days \(14 days while your account is less than 30 days old\)/)).toBeInTheDocument();
        expect(screen.getByText(/up to 5% of their reward/)).toBeInTheDocument();
    });

    it('lists each payout method with where it works, its minimum and fee', () => {
        render(<Earn {...FACTS} />);

        const table = screen.getByRole('table');
        const esewa = within(table).getByRole('row', { name: /eSewa/ });
        expect(within(esewa).getByText('Nepal')).toBeInTheDocument();
        expect(within(esewa).getByText('No fee')).toBeInTheDocument();

        const usdt = within(table).getByRole('row', { name: /USDT/ });
        expect(within(usdt).getByText('Outside Nepal')).toBeInTheDocument();
        expect(within(usdt).getByText('$5.00')).toBeInTheDocument();
        expect(within(usdt).getByText('$0.50 fee under $10.00')).toBeInTheDocument();
    });

    it('hides the referral section when referrals are off', () => {
        render(<Earn {...FACTS} referralPercent={null} />);

        expect(screen.queryByRole('heading', { name: 'Invite friends' })).not.toBeInTheDocument();
    });
});
