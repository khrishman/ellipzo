import { render, screen } from '@testing-library/react';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
    router: { post: vi.fn(), get: vi.fn() },
    usePage: () => ({ props: { errors: {}, auth: { permissions: [] }, url: '/admin/support' } }),
    useForm: (initialData: Record<string, unknown>) => {
        const [data, setData] = useState(initialData);
        return {
            data,
            setData: (k: string, v: unknown) => setData((p) => ({ ...p, [k]: v })),
            post: vi.fn(),
            reset: vi.fn(),
            processing: false,
            errors: {},
        };
    },
}));

vi.mock('@/layouts/admin-layout', () => ({ default: ({ children }: { children: React.ReactNode }) => <>{children}</> }));

import SupportTicketPage from './show';

const ticket = {
    id: '01JTICKET00000000000000001',
    reference: 'ABCD1234',
    subject: 'Deposit not added',
    category: 'deposit',
    categoryLabel: 'A deposit',
    status: 'open' as const,
    statusLabel: 'Needs a reply',
    user: { id: 7, name: 'Asha', email: 'asha@example.com' },
    assignedTo: null,
    assignedToViewer: false,
    isViewersOwn: false,
    createdAt: '2026-12-28T05:00:00Z',
    updatedAt: '2026-12-28T05:00:00Z',
    lastUserMessageAt: '2026-12-28T05:00:00Z',
    waitingSince: '2026-12-28T05:00:00Z',
    waitingHours: 1,
    linked: null,
    closedAt: null,
    closedBy: null,
    userSince: '2026-01-01T00:00:00Z',
    otherTickets: 0,
};

const messages = [
    { id: 'm1', kind: 'user' as const, author: 'Asha', body: 'Please check', createdAt: null, attachmentUrl: null },
    { id: 'm2', kind: 'note' as const, author: 'Ravi', body: 'Asked finance', createdAt: null, attachmentUrl: null },
];

describe('Staff support ticket page', () => {
    it('marks internal notes and offers the staff actions', () => {
        render(<SupportTicketPage ticket={ticket} messages={messages} canRespond maxMessageLength={5000} maxAttachmentKilobytes={5120} />);

        expect(screen.getByText(/internal note, the user cannot see this/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Assign to me' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Send reply' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Add note' })).toBeInTheDocument();
    });

    it('offers no actions on the viewer’s own request or without support.respond', () => {
        const { rerender } = render(
            <SupportTicketPage
                ticket={{ ...ticket, isViewersOwn: true }}
                messages={messages}
                canRespond
                maxMessageLength={5000}
                maxAttachmentKilobytes={5120}
            />,
        );
        expect(screen.getByText(/your own request/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Send reply' })).not.toBeInTheDocument();

        rerender(<SupportTicketPage ticket={ticket} messages={messages} canRespond={false} maxMessageLength={5000} maxAttachmentKilobytes={5120} />);
        expect(screen.queryByRole('button', { name: 'Assign to me' })).not.toBeInTheDocument();
    });
});
