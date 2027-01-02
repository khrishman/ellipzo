import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...props }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
}));

import HowItWorks from './how-it-works';

const usd = (formatted: string) => ({ atomic: '0', formatted, currency: 'USD' });

describe('Public how it works page', () => {
    it('describes both sides and the review rules instead of a placeholder', () => {
        render(
            <HowItWorks
                holdDays={7}
                newAccountHoldDays={14}
                newAccountAgeDays={30}
                reviewDays={4}
                minimumWithdrawal={usd('1.00')}
                referralPercent="5"
                payoutMethods={[
                    { label: 'Khalti', kind: 'wallet', countries: ['NP'], exceptCountries: [], minimum: usd('1.00'), fee: null, feeFreeFrom: null },
                ]}
            />,
        );

        expect(screen.queryByText(/being built/i)).not.toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'If you want to earn' })).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'If you want to advertise' })).toBeInTheDocument();
        expect(screen.getByText(/withdraw it to Khalti \(Nepal\)/)).toBeInTheDocument();
        expect(screen.getByText(/\(4 days unless they choose otherwise\)/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'More about earning' })).toHaveAttribute('href', '/earn');
    });
});
