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

import Advertise from './advertise';

describe('Public advertise page', () => {
    it('explains advertising instead of showing a placeholder, and links to sign up and sign in', () => {
        render(<Advertise platformFeePercent="10" platformFeeMode="on_top" />);

        expect(screen.queryByText(/being built/i)).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Create an account' })).toHaveAttribute('href', '/register');
        expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
        expect(screen.getByText(/adds a 10% platform fee on top/)).toBeInTheDocument();
    });

    it('describes the fee as taken from the reward when that mode is set', () => {
        render(<Advertise platformFeePercent="12.5" platformFeeMode="from_reward" />);

        expect(screen.getByText(/keeps a 12.5% platform fee from each reward/)).toBeInTheDocument();
    });
});
