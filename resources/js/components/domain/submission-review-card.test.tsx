import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { mockPost } = vi.hoisted(() => ({ mockPost: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    router: { post: mockPost },
}));

import type { ReviewSubmission } from '@/types/campaigns';

import { SubmissionReviewCard } from './submission-review-card';

const SUBMISSION: ReviewSubmission = {
    id: '01jsub',
    campaignId: '01jcam',
    campaignTitle: 'Follow our page',
    status: 'pending',
    statusLabel: 'Waiting for review',
    reward: { atomic: '500000', formatted: '0.50', currency: 'USD' },
    platformFee: { atomic: '50000', formatted: '0.05', currency: 'USD' },
    proofText: 'I followed as @ram',
    proofUrl: 'https://example.com/shot.png',
    worker: { username: 'ram', name: null, email: null },
    submittedAt: '2026-12-27T05:00:00+00:00',
    reviewedAt: null,
    rejectionReason: null,
    reviewDueAt: '2026-12-30T05:00:00+00:00',
    autoApproved: false,
    revisionNote: null,
    revisionDueAt: null,
    resubmittedAt: null,
    images: [],
    canReview: true,
    canRevise: true,
};

describe('SubmissionReviewCard', () => {
    beforeEach(() => mockPost.mockReset());

    it('shows the proof and only the username to advertisers', () => {
        render(<SubmissionReviewCard submission={SUBMISSION} actionBase="/advertise/submissions" />);

        expect(screen.getByText('I followed as @ram')).toBeInTheDocument();
        expect(screen.getByText(/@ram ·/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'https://example.com/shot.png' })).toHaveAttribute('rel', 'noopener noreferrer nofollow');
    });

    it('approves with one click', async () => {
        render(<SubmissionReviewCard submission={SUBMISSION} actionBase="/advertise/submissions" />);

        await userEvent.click(screen.getByRole('button', { name: 'Approve' }));

        expect(mockPost).toHaveBeenCalledWith('/advertise/submissions/01jsub/approve', {}, expect.any(Object));
    });

    it('asks for a reason before rejecting', async () => {
        render(<SubmissionReviewCard submission={SUBMISSION} actionBase="/admin/submissions" />);

        await userEvent.click(screen.getByRole('button', { name: 'Reject' }));
        await userEvent.type(screen.getByLabelText(/why are you rejecting/i), 'Screenshot is not yours');
        await userEvent.click(screen.getByRole('button', { name: 'Reject submission' }));

        expect(mockPost).toHaveBeenCalledWith('/admin/submissions/01jsub/reject', { reason: 'Screenshot is not yours' }, expect.any(Object));
    });

    it('has no review buttons once reviewed', () => {
        render(
            <SubmissionReviewCard
                submission={{ ...SUBMISSION, status: 'rejected', statusLabel: 'Rejected', canReview: false, rejectionReason: 'Wrong account' }}
                actionBase="/advertise/submissions"
            />,
        );

        expect(screen.queryByRole('button', { name: 'Approve' })).not.toBeInTheDocument();
        expect(screen.getByText('Reason: Wrong account')).toBeInTheDocument();
    });

    it('shows the review deadline and the screenshots', () => {
        render(
            <SubmissionReviewCard
                submission={{ ...SUBMISSION, images: [{ id: 'img1', url: '/proof-images/img1' }] }}
                actionBase="/advertise/submissions"
            />,
        );

        expect(screen.getByText(/or it is approved and paid automatically/)).toBeInTheDocument();
        expect(screen.getByRole('img', { name: 'Screenshot 1' })).toHaveAttribute('src', '/proof-images/img1');
    });

    it('sends a proof back with a note', async () => {
        render(<SubmissionReviewCard submission={SUBMISSION} actionBase="/advertise/submissions" />);

        await userEvent.click(screen.getByRole('button', { name: 'Ask for changes' }));
        await userEvent.type(screen.getByLabelText(/what should the worker change/i), 'Show the follow button');
        await userEvent.click(screen.getByRole('button', { name: 'Send back to fix' }));

        expect(mockPost).toHaveBeenCalledWith('/advertise/submissions/01jsub/revise', { reason: 'Show the follow button' }, expect.any(Object));
    });

    it('offers no second revision', () => {
        render(<SubmissionReviewCard submission={{ ...SUBMISSION, canRevise: false }} actionBase="/advertise/submissions" />);

        expect(screen.queryByRole('button', { name: 'Ask for changes' })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Reject' })).toBeInTheDocument();
    });

    it('says when a proof was sent back or approved automatically', () => {
        const { rerender } = render(
            <SubmissionReviewCard
                submission={{
                    ...SUBMISSION,
                    status: 'revision_requested',
                    statusLabel: 'Changes requested',
                    canReview: false,
                    canRevise: false,
                    revisionNote: 'Blurry screenshot',
                }}
                actionBase="/advertise/submissions"
            />,
        );

        expect(screen.getByText(/Sent back to the worker: Blurry screenshot/)).toBeInTheDocument();

        rerender(
            <SubmissionReviewCard
                submission={{ ...SUBMISSION, status: 'approved', statusLabel: 'Approved', canReview: false, canRevise: false, autoApproved: true }}
                actionBase="/advertise/submissions"
            />,
        );

        expect(screen.getByText('Approved automatically after the review deadline.')).toBeInTheDocument();
    });
});
