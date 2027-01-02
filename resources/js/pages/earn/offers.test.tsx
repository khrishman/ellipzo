import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
}));

import Offers from './offers';

describe('Offers and surveys page', () => {
    it('shows the partner offerwall and the worker rewards', () => {
        render(
            <Offers
                blockedReason={null}
                holdDays={14}
                offerwalls={[{ key: 'lootably', label: 'Offers and surveys (Lootably)', url: 'https://wall.example.test/?sid=7' }]}
                conversions={[
                    {
                        id: '01jconv',
                        offerName: 'Survey about phones',
                        reward: { atomic: '700000', formatted: '0.70', currency: 'USD' },
                        status: 'held',
                        statusLabel: 'On hold',
                        maturesAt: '2027-01-16T00:00:00Z',
                        createdAt: '2027-01-02T00:00:00Z',
                    },
                ]}
            />,
        );

        expect(screen.getByTitle('Offers and surveys (Lootably)')).toHaveAttribute('src', 'https://wall.example.test/?sid=7');
        expect(screen.getByText('Survey about phones')).toBeInTheDocument();
        expect(screen.getByText('0.70 USD')).toBeInTheDocument();
        expect(screen.getByText(/on hold for 14 days/i)).toBeInTheDocument();
    });

    it('explains why offers are unavailable', () => {
        render(
            <Offers
                blockedReason="Offers and surveys are not available yet. Please check back soon."
                holdDays={14}
                offerwalls={[]}
                conversions={[]}
            />,
        );

        expect(screen.getByText(/not available yet/i)).toBeInTheDocument();
        expect(screen.queryByTitle(/lootably/i)).not.toBeInTheDocument();
    });
});
