import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const page = vi.hoisted(() => ({ current: { url: '/dashboard', props: {} as Record<string, unknown> } }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => page.current,
    Link: ({ href, children, ...props }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
}));

import { NotificationBell } from './notification-bell';

beforeEach(() => {
    page.current = { url: '/dashboard', props: {} };
});

describe('NotificationBell', () => {
    it('links to the notifications page with no badge when nothing is unread', () => {
        page.current.props = { notifications: { unread: 0 } };
        render(<NotificationBell />);

        const link = screen.getByRole('link', { name: 'Notifications' });
        expect(link).toHaveAttribute('href', '/notifications');
        expect(link.textContent).toBe('');
    });

    it('shows the unread count', () => {
        page.current.props = { notifications: { unread: 3 } };
        render(<NotificationBell />);

        expect(screen.getByRole('link', { name: 'Notifications, 3 unread' })).toHaveTextContent('3');
    });

    it('caps the badge at 99+', () => {
        page.current.props = { notifications: { unread: 250 } };
        render(<NotificationBell />);

        expect(screen.getByRole('link', { name: 'Notifications, 250 unread' })).toHaveTextContent('99+');
    });

    it('works without the shared prop', () => {
        render(<NotificationBell />);

        expect(screen.getByRole('link', { name: 'Notifications' })).toBeInTheDocument();
    });
});
