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
    Link: ({ href, children, ...props }: Record<string, unknown> & { href: string; children: React.ReactNode }) => (
        <a href={href} className={props.className as string | undefined}>
            {children}
        </a>
    ),
    router: { post: mockRouterPost },
    usePage: () => ({ props: { errors: {} } }),
    useForm: (initialData: Record<string, unknown>) => {
        const [data, setDataState] = useState(initialData);

        return {
            data,
            setData: (keyOrUpdater: string | ((prev: Record<string, unknown>) => Record<string, unknown>), value?: unknown) =>
                typeof keyOrUpdater === 'function' ? setDataState(keyOrUpdater) : setDataState((prev) => ({ ...prev, [keyOrUpdater]: value })),
            post: (url: string, options: unknown) => mockPost(url, data, options),
            reset: () => setDataState(initialData),
            processing: false,
            errors: {},
        };
    },
}));

import SupportCreate from './create';
import SupportIndex from './index';
import SupportShow from './show';

const categories = [
    { value: 'deposit', label: 'A deposit', linkType: 'deposit' },
    { value: 'account', label: 'My account', linkType: null },
];

const createProps = {
    categories,
    linkChoices: { deposit: [{ id: '01JDEPOSIT0000000000000001', label: 'NPR 1000.00 by eSewa, waiting for review' }], withdrawal: [] },
    selectedCategory: null,
    selectedItem: null,
    canOpen: true,
    blockedReason: null,
    maxMessageLength: 5000,
    maxAttachmentKilobytes: 5120,
};

const ticket = {
    id: '01JTICKET00000000000000001',
    reference: 'ABCD1234',
    subject: 'Deposit not added',
    category: 'deposit',
    categoryLabel: 'A deposit',
    status: 'answered' as const,
    statusLabel: 'Replied, waiting for you',
    createdAt: '2026-12-28T05:00:00Z',
    updatedAt: '2026-12-28T06:00:00Z',
};

beforeEach(() => {
    mockPost.mockReset();
    mockRouterPost.mockReset();
});

describe('Support list', () => {
    it('lists requests and links to a new one', () => {
        render(<SupportIndex tickets={[ticket]} canOpen blockedReason={null} />);

        expect(screen.getByText('Deposit not added')).toBeInTheDocument();
        expect(screen.getByText('Replied, waiting for you')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'New request' })).toHaveAttribute('href', '/support/new');
    });

    it('explains why a new request cannot be opened', () => {
        render(<SupportIndex tickets={[]} canOpen={false} blockedReason="You already have the most open requests." />);

        expect(screen.queryByRole('link', { name: 'New request' })).not.toBeInTheDocument();
        expect(screen.getByRole('status')).toHaveTextContent('You already have the most open requests.');
    });
});

describe('New support request', () => {
    it('only asks which item for categories that link to one, and sends the form', async () => {
        const user = userEvent.setup();
        render(<SupportCreate {...createProps} />);

        await user.selectOptions(screen.getByLabelText('What is it about?'), 'account');
        expect(screen.queryByLabelText(/Which deposit/)).not.toBeInTheDocument();

        await user.selectOptions(screen.getByLabelText('What is it about?'), 'deposit');
        await user.selectOptions(screen.getByLabelText(/Which deposit/), '01JDEPOSIT0000000000000001');
        await user.type(screen.getByLabelText('Subject'), 'Deposit not added');
        await user.type(screen.getByLabelText('Message'), 'I paid yesterday.');
        await user.click(screen.getByRole('button', { name: 'Send request' }));

        expect(mockPost).toHaveBeenCalledWith(
            '/support',
            expect.objectContaining({ category: 'deposit', item: '01JDEPOSIT0000000000000001', subject: 'Deposit not added' }),
            expect.objectContaining({ forceFormData: true }),
        );
    });
});

describe('Support request page', () => {
    const showProps = {
        ticket: {
            ...ticket,
            linked: { type: 'deposit', label: 'NPR 1000.00 by eSewa', url: '/advertise/funds' },
            closedAt: null,
            canReply: true,
            canClose: true,
            reopenUntil: null,
        },
        messages: [
            { id: 'm1', fromStaff: false, author: 'You', body: 'I paid yesterday.', createdAt: '2026-12-28T05:00:00Z', attachmentUrl: null },
            { id: 'm2', fromStaff: true, author: 'Ellipzo support', body: 'Found it.', createdAt: '2026-12-28T06:00:00Z', attachmentUrl: '/x' },
        ],
        maxMessageLength: 5000,
        maxAttachmentKilobytes: 5120,
    };

    it('shows the thread, the linked item, and lets the user reply or close', async () => {
        const user = userEvent.setup();
        render(<SupportShow {...showProps} />);

        expect(screen.getByText('Found it.')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'NPR 1000.00 by eSewa' })).toHaveAttribute('href', '/advertise/funds');
        expect(screen.getByRole('link', { name: 'View screenshot' })).toHaveAttribute('href', '/x');

        await user.type(screen.getByLabelText('Message'), 'Thanks');
        await user.click(screen.getByRole('button', { name: 'Send reply' }));
        expect(mockPost).toHaveBeenCalledWith(`/support/${ticket.id}/reply`, expect.objectContaining({ message: 'Thanks' }), expect.anything());

        await user.click(screen.getByRole('button', { name: 'Mark as solved' }));
        expect(mockRouterPost).toHaveBeenCalledWith(`/support/${ticket.id}/close`, {}, expect.anything());
    });

    it('offers a new request once a closed one can no longer be reopened', () => {
        render(<SupportShow {...showProps} ticket={{ ...showProps.ticket, status: 'closed', canReply: false, canClose: false }} />);

        expect(screen.queryByRole('button', { name: 'Send reply' })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Open a new request' })).toHaveAttribute('href', '/support/new');
    });
});
