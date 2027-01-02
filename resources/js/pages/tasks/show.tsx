import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate, formatMoney } from '@/lib/format';
import { advertiserRecordText } from '@/lib/workers';
import type { AdvertiserReviewRecord, TaskItem, WorkerSubmission } from '@/types/campaigns';

interface TaskShowProps {
    task: TaskItem;
    canSubmit: boolean;
    submission: WorkerSubmission | null;
    advertiserRecord?: AdvertiserReviewRecord;
}

export default function TaskShow({ task, canSubmit, submission, advertiserRecord }: TaskShowProps) {
    const { data, setData, post, processing, errors } = useForm({ proof_text: '', proof_url: '' });
    const generalError = (errors as Record<string, string | undefined>).task;

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        post(`/tasks/${task.id}/submissions`, { preserveScroll: true });
    }

    return (
        <>
            <Head title={task.title} />

            <div className="max-w-2xl space-y-6">
                <Link href="/tasks" className="text-body-sm focus-ring rounded-sm text-brand-700">
                    &larr; All tasks
                </Link>

                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">{task.title}</h1>
                    <p className="text-body text-neutral-600">
                        Reward {formatMoney(task.reward)}
                        {task.endsAt && <> &middot; ends {formatDate(task.endsAt)}</>}
                    </p>
                    {advertiserRecord && <p className="text-body-sm text-neutral-500">{advertiserRecordText(advertiserRecord)}</p>}
                </div>

                <section className="space-y-3 rounded-lg border border-neutral-200 bg-white p-6" aria-labelledby="instructions-heading">
                    <h2 id="instructions-heading" className="text-h4 text-neutral-900">
                        What to do
                    </h2>
                    <p className="text-body whitespace-pre-line text-neutral-700">{task.instructions}</p>
                    {task.taskUrl && (
                        <a
                            href={task.taskUrl}
                            target="_blank"
                            rel="noopener noreferrer nofollow"
                            className="text-body-sm focus-ring break-all text-brand-700 underline"
                        >
                            Open the task link
                        </a>
                    )}
                    <h3 className="text-label pt-2 text-neutral-900">Proof to send</h3>
                    <p className="text-body-sm whitespace-pre-line text-neutral-700">{task.proofInstructions}</p>
                </section>

                {submission && (
                    <section className="space-y-2 rounded-lg border border-neutral-200 bg-white p-6" aria-labelledby="submission-heading">
                        <div className="flex items-center justify-between gap-3">
                            <h2 id="submission-heading" className="text-h4 text-neutral-900">
                                Your submission
                            </h2>
                            <StatusPill status={submission.status} label={submission.statusLabel} />
                        </div>
                        <p className="text-body-sm text-neutral-600">Sent {formatDate(submission.submittedAt)}</p>
                        {submission.status === 'approved' && (
                            <p className="text-body-sm text-neutral-700">
                                {submission.isAvailable
                                    ? 'The reward is in your available balance.'
                                    : `The reward is on hold until ${formatDate(submission.availableAt)}, then it moves to your available balance.`}
                            </p>
                        )}
                        {submission.rejectionReason && <p className="text-body-sm text-danger-text">Reason: {submission.rejectionReason}</p>}
                    </section>
                )}

                {generalError && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {generalError}
                    </p>
                )}

                {canSubmit && (
                    <form onSubmit={handleSubmit} className="space-y-4 rounded-lg border border-neutral-200 bg-white p-6">
                        <h2 className="text-h4 text-neutral-900">Send your proof</h2>

                        <div>
                            <label htmlFor="proof_text" className="text-label block text-neutral-700">
                                Proof
                            </label>
                            <textarea
                                id="proof_text"
                                required
                                maxLength={2000}
                                rows={4}
                                value={data.proof_text}
                                onChange={(e) => setData('proof_text', e.target.value)}
                                aria-invalid={errors.proof_text ? 'true' : undefined}
                                className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                            />
                            {errors.proof_text && <p className="text-body-sm mt-1.5 text-danger-text">{errors.proof_text}</p>}
                        </div>

                        <div>
                            <label htmlFor="proof_url" className="text-label block text-neutral-700">
                                Link to a screenshot or post (optional)
                            </label>
                            <input
                                id="proof_url"
                                type="url"
                                value={data.proof_url}
                                onChange={(e) => setData('proof_url', e.target.value)}
                                aria-invalid={errors.proof_url ? 'true' : undefined}
                                className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                            />
                            {errors.proof_url && <p className="text-body-sm mt-1.5 text-danger-text">{errors.proof_url}</p>}
                        </div>

                        <p className="text-caption text-neutral-500">You can send proof for each task once.</p>

                        <Button type="submit" isLoading={processing}>
                            Send proof
                        </Button>
                    </form>
                )}
            </div>
        </>
    );
}

TaskShow.layout = (page: ReactElement) => <AppLayout pageTitle="Task">{page as ReactNode}</AppLayout>;
