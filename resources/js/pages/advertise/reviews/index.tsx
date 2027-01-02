import { Head } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactElement, ReactNode } from 'react';

import { BulkReviewBar } from '@/components/domain/bulk-review-bar';
import { SubmissionReviewCard } from '@/components/domain/submission-review-card';
import AppLayout from '@/layouts/app-layout';
import type { ReviewSubmission } from '@/types/campaigns';

export default function Reviews({ submissions }: { submissions: ReviewSubmission[] }) {
    const [notice, setNotice] = useState<string | null>(null);
    const [selected, setSelected] = useState<string[]>([]);
    const pendingIds = submissions.filter((s) => s.canReview).map((s) => s.id);
    const toggle = (id: string) => setSelected((current) => (current.includes(id) ? current.filter((x) => x !== id) : [...current, id]));

    return (
        <>
            <Head title="Review submissions" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Review submissions</h1>
                    <p className="text-body text-neutral-600">
                        Proof waiting on you, oldest first. Approving pays the worker from the campaign budget.
                    </p>
                </div>

                {notice && (
                    <p className="text-body-sm rounded-md border border-success-200 bg-success-50 px-4 py-3 text-success-700" role="status">
                        {notice}
                    </p>
                )}

                <BulkReviewBar
                    action="/advertise/submissions/bulk"
                    selected={selected.filter((id) => pendingIds.includes(id))}
                    allIds={pendingIds}
                    onSelectionChange={setSelected}
                />

                {submissions.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">Nothing to review right now.</p>
                ) : (
                    <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                        {submissions.map((submission) => (
                            <SubmissionReviewCard
                                key={submission.id}
                                submission={submission}
                                actionBase="/advertise/submissions"
                                showCampaign
                                onDone={setNotice}
                                selected={selected.includes(submission.id)}
                                onToggleSelected={() => toggle(submission.id)}
                                listActions
                            />
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

Reviews.layout = (page: ReactElement) => <AppLayout pageTitle="Review submissions">{page as ReactNode}</AppLayout>;
