import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactElement, ReactNode } from 'react';

import { BulkReviewBar } from '@/components/domain/bulk-review-bar';
import { SubmissionReviewCard } from '@/components/domain/submission-review-card';
import AdminLayout from '@/layouts/admin-layout';
import { cn } from '@/lib/utils';
import type { ReviewSubmission } from '@/types/campaigns';

interface AdminSubmissionsProps {
    submissions: ReviewSubmission[];
    filter: string;
    filters: string[];
}

const filterLabels: Record<string, string> = {
    pending: 'Waiting',
    revision_requested: 'Sent back',
    approved: 'Approved',
    rejected: 'Rejected',
    all: 'All',
};

export default function AdminSubmissions({ submissions, filter, filters }: AdminSubmissionsProps) {
    const [notice, setNotice] = useState<string | null>(null);
    const [selected, setSelected] = useState<string[]>([]);
    const pendingIds = submissions.filter((s) => s.canReview).map((s) => s.id);
    const toggle = (id: string) => setSelected((current) => (current.includes(id) ? current.filter((x) => x !== id) : [...current, id]));

    return (
        <>
            <Head title="Submissions" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Submissions</h1>
                    <p className="text-body text-neutral-600">Step in on task proof when an advertiser hasn't reviewed it or there's a dispute.</p>
                </div>

                <nav className="flex flex-wrap gap-2" aria-label="Filter submissions">
                    {filters.map((value) => (
                        <Link
                            key={value}
                            href={`/admin/submissions?status=${value}`}
                            aria-current={value === filter ? 'page' : undefined}
                            className={cn(
                                'focus-ring text-body-sm rounded-full border px-3 py-1',
                                value === filter ? 'border-brand-600 bg-brand-50 text-brand-700' : 'border-neutral-300 text-neutral-700',
                            )}
                        >
                            {filterLabels[value] ?? value}
                        </Link>
                    ))}
                </nav>

                {notice && (
                    <p className="text-body-sm rounded-md border border-success-200 bg-success-50 px-4 py-3 text-success-700" role="status">
                        {notice}
                    </p>
                )}

                <BulkReviewBar
                    action="/admin/submissions/bulk"
                    selected={selected.filter((id) => pendingIds.includes(id))}
                    allIds={pendingIds}
                    onSelectionChange={setSelected}
                />

                {submissions.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">No submissions here.</p>
                ) : (
                    <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                        {submissions.map((submission) => (
                            <SubmissionReviewCard
                                key={submission.id}
                                submission={submission}
                                actionBase="/admin/submissions"
                                showCampaign
                                onDone={setNotice}
                                selected={selected.includes(submission.id)}
                                onToggleSelected={() => toggle(submission.id)}
                            />
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

AdminSubmissions.layout = (page: ReactElement) => <AdminLayout pageTitle="Submissions">{page as ReactNode}</AdminLayout>;
