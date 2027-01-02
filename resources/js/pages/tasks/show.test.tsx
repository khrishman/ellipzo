import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { mockPost, pageErrors } = vi.hoisted(() => ({ mockPost: vi.fn(), pageErrors: { current: {} as Record<string, string> } }));

vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');

    return {
        Head: () => null,
        Link: ({ href, children }: { href: string; children: ReactNode }) => <a href={href}>{children}</a>,
        usePage: () => ({ props: { errors: pageErrors.current } }),
        useForm: <T extends Record<string, unknown>>(initial: T) => {
            const [data, setState] = useState<T>(initial);

            return {
                data,
                setData: (key: keyof T, value: unknown) => setState((previous) => ({ ...previous, [key]: value })),
                post: (url: string, options: unknown) => mockPost(url, data, options),
                processing: false,
                errors: {},
            };
        },
    };
});

import type { TaskItem, WorkerSubmission } from '@/types/campaigns';

import TaskShow from './show';

const TASK: TaskItem = {
    id: '01jtask',
    title: 'Follow our page',
    reward: { atomic: '500000', formatted: '0.50', currency: 'USD' },
    slotsLeft: 3,
    endsAt: null,
    instructions: 'Follow the page.',
    proofInstructions: 'Send a screenshot.',
    taskUrl: null,
    reviewDays: 3,
    proofImagesRequired: 1,
};

const SUBMISSION: WorkerSubmission = {
    id: '01jsub',
    campaignId: '01jtask',
    campaignTitle: 'Follow our page',
    status: 'revision_requested',
    statusLabel: 'Changes requested',
    reward: TASK.reward,
    submittedAt: '2027-01-01T05:00:00+00:00',
    reviewedAt: null,
    availableAt: null,
    isAvailable: false,
    rejectionReason: null,
    reviewDueAt: null,
    autoApproved: false,
    revisionNote: 'Show the follow button',
    revisionDueAt: '2027-01-04T05:00:00+00:00',
    canResubmit: true,
    images: [],
};

describe('Task page', () => {
    beforeEach(() => {
        mockPost.mockReset();
        pageErrors.current = {};
    });

    it('asks for the required screenshots and sends them with the proof', async () => {
        render(<TaskShow task={TASK} canSubmit submission={null} maxProofImages={5} maxProofImageKilobytes={5120} />);

        expect(screen.getByText('Include 1 screenshot.')).toBeInTheDocument();
        expect(screen.getByText(/has 3 days to review your proof/)).toBeInTheDocument();

        const file = new File(['png'], 'shot.png', { type: 'image/png' });
        await userEvent.type(screen.getByLabelText('Proof'), 'Followed as @ram');
        await userEvent.upload(screen.getByLabelText('Screenshots (1 required)'), file);
        // jsdom does not count uploaded files for a required file input, so submit the form directly.
        fireEvent.submit(screen.getByRole('button', { name: 'Send proof' }).closest('form')!);

        expect(mockPost).toHaveBeenCalledWith(
            '/tasks/01jtask/submissions',
            { proof_text: 'Followed as @ram', proof_url: '', proof_images: [file] },
            expect.objectContaining({ forceFormData: true }),
        );
    });

    it('shows the advertiser’s note and a form to send new proof', async () => {
        render(<TaskShow task={TASK} canSubmit={false} submission={SUBMISSION} maxProofImages={5} maxProofImageKilobytes={5120} />);

        expect(screen.getByText(/asked you to change your proof: Show the follow button/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Send proof' })).not.toBeInTheDocument();

        await userEvent.type(screen.getByLabelText('Proof'), 'Now with the button');
        await userEvent.upload(screen.getByLabelText('Screenshots (1 required)'), new File(['png'], 'new.png', { type: 'image/png' }));
        fireEvent.submit(screen.getByRole('button', { name: 'Send new proof' }).closest('form')!);

        expect(mockPost).toHaveBeenCalledWith('/tasks/01jtask/submissions/resubmit', expect.any(Object), expect.any(Object));
    });

    it('shows a server error about the task', () => {
        pageErrors.current = { task: 'This task needs more screenshots.' };

        render(<TaskShow task={TASK} canSubmit submission={null} maxProofImages={5} maxProofImageKilobytes={5120} />);

        expect(screen.getByRole('alert')).toHaveTextContent('This task needs more screenshots.');
    });
});
