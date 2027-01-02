import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import AppLayout from '@/layouts/app-layout';
import { formatDate, formatMoney } from '@/lib/format';
import type { MoneyAmount, WorkerLevelRule, WorkerSubmission } from '@/types/campaigns';

interface OwnWorkerStats {
    approved: number;
    rejected: number;
    pending: number;
    approvalRate: number | null;
    level: number;
    nextLevel: WorkerLevelRule | null;
}

interface SubmissionsProps {
    balances: { pending: MoneyAmount; available: MoneyAmount };
    stats?: OwnWorkerStats;
    levels?: WorkerLevelRule[];
    submissions: WorkerSubmission[];
}

function nextLevelText(stats: OwnWorkerStats): string {
    if (!stats.nextLevel) {
        return 'You are at the top level.';
    }

    const needed = Math.max(0, stats.nextLevel.approved - stats.approved);
    const parts = [];

    if (needed > 0) {
        parts.push(`${needed} more approved ${needed === 1 ? 'task' : 'tasks'}`);
    }

    if (stats.approvalRate === null || stats.approvalRate < stats.nextLevel.approvalRate) {
        parts.push(`at least ${stats.nextLevel.approvalRate}% of your tasks approved`);
    }

    return `Level ${stats.nextLevel.level} needs ${parts.join(' and ')}.`;
}

export default function Submissions({ balances, stats, submissions }: SubmissionsProps) {
    return (
        <>
            <Head title="Submissions" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Submissions</h1>
                    <p className="text-body text-neutral-600">Tasks you've sent proof for, and where each reward stands.</p>
                </div>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2" role="group" aria-label="Task reward balances">
                    <div className="rounded-lg border border-neutral-200 bg-white p-4">
                        <p className="text-caption text-neutral-500">On hold</p>
                        <p className="text-h4 mt-1 text-neutral-900">{formatMoney(balances.pending)}</p>
                        <p className="text-caption mt-1 text-neutral-500">Approved rewards waiting out their hold period.</p>
                    </div>
                    <div className="rounded-lg border border-neutral-200 bg-white p-4">
                        <p className="text-caption text-neutral-500">Available</p>
                        <p className="text-h4 mt-1 text-neutral-900">{formatMoney(balances.available)}</p>
                        <p className="text-caption mt-1 text-neutral-500">Ready to use or withdraw.</p>
                    </div>
                </div>

                {stats && (
                    <div className="rounded-lg border border-neutral-200 bg-white p-4" data-testid="worker-level">
                        <p className="text-caption text-neutral-500">Your worker level</p>
                        <p className="text-h4 mt-1 text-neutral-900">Level {stats.level}</p>
                        <p className="text-body-sm mt-1 text-neutral-600">
                            {stats.approved} approved, {stats.rejected} rejected
                            {stats.approvalRate !== null ? ` (${stats.approvalRate}% approved)` : ''}. {nextLevelText(stats)} Some advertisers only
                            show their tasks to higher levels.
                        </p>
                    </div>
                )}

                {submissions.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">
                        You haven't sent any proof yet.{' '}
                        <Link href="/tasks" className="focus-ring rounded-sm text-brand-700 underline">
                            Find a task
                        </Link>
                    </p>
                ) : (
                    <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                        {submissions.map((item) => (
                            <li key={item.id} className="flex flex-wrap items-start justify-between gap-3 p-4">
                                <div className="space-y-1">
                                    <p className="text-body font-medium text-neutral-900">{item.campaignTitle}</p>
                                    <p className="text-body-sm text-neutral-600">
                                        {formatMoney(item.reward)} &middot; sent {formatDate(item.submittedAt)}
                                    </p>
                                    {item.status === 'approved' && !item.isAvailable && (
                                        <p className="text-caption text-neutral-500">On hold until {formatDate(item.availableAt)}</p>
                                    )}
                                    {item.status === 'revision_requested' && (
                                        <p className="text-body-sm text-warning-text">
                                            Changes asked for: {item.revisionNote}
                                            {item.canResubmit && (
                                                <>
                                                    {' '}
                                                    <Link
                                                        href={`/tasks/${item.campaignId}`}
                                                        className="focus-ring rounded-sm text-brand-700 underline"
                                                    >
                                                        Send new proof
                                                    </Link>
                                                    {item.revisionDueAt && <> by {formatDate(item.revisionDueAt)}</>}
                                                </>
                                            )}
                                        </p>
                                    )}
                                    {item.status === 'pending' && item.reviewDueAt && (
                                        <p className="text-caption text-neutral-500">
                                            Approved automatically if not reviewed by {formatDate(item.reviewDueAt)}
                                        </p>
                                    )}
                                    {item.rejectionReason && <p className="text-body-sm text-danger-text">Reason: {item.rejectionReason}</p>}
                                </div>
                                <StatusPill status={item.status} label={item.isAvailable ? 'Paid' : item.statusLabel} />
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

Submissions.layout = (page: ReactElement) => <AppLayout pageTitle="Submissions">{page as ReactNode}</AppLayout>;
