import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import AppLayout from '@/layouts/app-layout';
import { formatDate, formatMoney } from '@/lib/format';
import type { TaskItem } from '@/types/campaigns';

interface TasksProps {
    tasks: TaskItem[];
    blockedReason: string | null;
}

export default function Tasks({ tasks, blockedReason }: TasksProps) {
    return (
        <>
            <Head title="Tasks" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Tasks</h1>
                    <p className="text-body text-neutral-600">Do a task, send your proof, and get paid once the advertiser approves it.</p>
                </div>

                {blockedReason ? (
                    <p className="text-body max-w-lg rounded-lg border border-neutral-200 bg-white p-6 text-neutral-600">{blockedReason}</p>
                ) : tasks.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">There are no tasks for you right now. Check back later.</p>
                ) : (
                    <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                        {tasks.map((task) => (
                            <li key={task.id}>
                                <Link
                                    href={`/tasks/${task.id}`}
                                    className="focus-ring flex flex-wrap items-center justify-between gap-3 p-4 hover:bg-neutral-50"
                                >
                                    <div className="space-y-1">
                                        <p className="text-body font-medium text-neutral-900">{task.title}</p>
                                        <p className="text-body-sm text-neutral-600">
                                            {task.slotsLeft} {task.slotsLeft === 1 ? 'slot' : 'slots'} left
                                            {task.endsAt && <> &middot; ends {formatDate(task.endsAt)}</>}
                                        </p>
                                    </div>
                                    <span className="text-body font-semibold text-neutral-900">{formatMoney(task.reward)}</span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

Tasks.layout = (page: ReactElement) => <AppLayout pageTitle="Tasks">{page as ReactNode}</AppLayout>;
