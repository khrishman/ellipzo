import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, method, as, preserveScroll, ...props }: Record<string, unknown> & { href: string; children: React.ReactNode }) => {
        void preserveScroll;
        return (
            <a href={href} data-method={method as string | undefined} data-as={as as string | undefined} {...props}>
                {children}
            </a>
        );
    },
}));

import Notifications, { type NotificationItem } from './index';

const item = (overrides: Partial<NotificationItem> = {}): NotificationItem => ({
    id: '9b1c4c1e-0000-4000-8000-000000000001',
    type: 'withdrawal_paid',
    group: 'Withdrawals',
    title: 'Withdrawal paid: $5.00',
    body: 'We sent NPR 667.50 ($5.00) to your eSewa account.',
    detail: 'Payment reference: ESW-1',
    url: '/withdrawals',
    readAt: null,
    createdAt: '2026-12-28T05:00:00Z',
    ...overrides,
});

const pagination = { currentPage: 1, lastPage: 1, total: 1, previousPageUrl: null, nextPageUrl: null };

describe('Notifications page', () => {
    it('lists notices and opens each one through a POST', () => {
        render(<Notifications items={[item()]} pagination={pagination} unreadCount={1} />);

        expect(screen.getByText('1 unread.')).toBeInTheDocument();
        expect(screen.getByText('Payment reference: ESW-1')).toBeInTheDocument();
        expect(screen.getByText('(unread)')).toBeInTheDocument();

        const open = screen.getByText('Withdrawal paid: $5.00').closest('a');
        expect(open).toHaveAttribute('href', '/notifications/9b1c4c1e-0000-4000-8000-000000000001/open');
        expect(open).toHaveAttribute('data-method', 'post');

        expect(screen.getByText('Mark all as read').closest('a')).toHaveAttribute('href', '/notifications/read-all');
    });

    it('hides mark-all when everything is read', () => {
        render(<Notifications items={[item({ readAt: '2026-12-28T06:00:00Z' })]} pagination={pagination} unreadCount={0} />);

        expect(screen.getByText('You have read everything.')).toBeInTheDocument();
        expect(screen.queryByText('Mark all as read')).not.toBeInTheDocument();
        expect(screen.queryByText('(unread)')).not.toBeInTheDocument();
    });

    it('shows an empty state', () => {
        render(<Notifications items={[]} pagination={{ ...pagination, total: 0 }} unreadCount={0} />);

        expect(screen.getByText(/Nothing yet/)).toBeInTheDocument();
    });

    it('pages through older notices', () => {
        render(
            <Notifications
                items={[item()]}
                pagination={{ currentPage: 1, lastPage: 2, total: 25, previousPageUrl: null, nextPageUrl: '/notifications?page=2' }}
                unreadCount={1}
            />,
        );

        expect(screen.getByText('Page 1 of 2')).toBeInTheDocument();
        expect(screen.getByText('Older').closest('a')).toHaveAttribute('href', '/notifications?page=2');
    });
});
