import { render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, className }: { href: string; children: ReactNode; className?: string }) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
}));

import Tasks from './index';

describe('Tasks page', () => {
    it('lists open tasks with their reward and slots left', () => {
        render(
            <Tasks
                blockedReason={null}
                tasks={[
                    {
                        id: '01jtask',
                        title: 'Follow our page',
                        reward: { atomic: '500000', formatted: '0.50', currency: 'USD' },
                        slotsLeft: 1,
                        endsAt: null,
                    },
                ]}
            />,
        );

        expect(screen.getByRole('link', { name: /follow our page/i })).toHaveAttribute('href', '/tasks/01jtask');
        expect(screen.getByText('0.50 USD')).toBeInTheDocument();
        expect(screen.getByText(/1 slot left/)).toBeInTheDocument();
    });

    it('explains why tasks are unavailable', () => {
        render(<Tasks blockedReason="Tasks are not available for your account yet." tasks={[]} />);

        expect(screen.getByText('Tasks are not available for your account yet.')).toBeInTheDocument();
    });
});
