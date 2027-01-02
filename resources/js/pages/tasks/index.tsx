import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate, formatMoney } from '@/lib/format';
import type { TaskItem } from '@/types/campaigns';

type TaskSort = 'reward' | 'newest' | 'ending';

interface TasksProps {
    tasks: TaskItem[];
    blockedReason: string | null;
    filters?: { q: string; sort: TaskSort };
    pagination?: { page: number; lastPage: number; total: number; prevUrl: string | null; nextUrl: string | null } | null;
}

const sortLabels: Record<TaskSort, string> = { reward: 'Highest reward', newest: 'Newest', ending: 'Ending soonest' };

export default function Tasks({ tasks, blockedReason, filters = { q: '', sort: 'reward' }, pagination = null }: TasksProps) {
    const [search, setSearch] = useState(filters.q);

    function load(next: { q?: string; sort?: TaskSort }) {
        const params = { q: next.q ?? filters.q, sort: next.sort ?? filters.sort };

        router.get('/tasks', Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== 'reward')), {
            preserveState: true,
            preserveScroll: true,
        });
    }

    function handleSearch(event: FormEvent) {
        event.preventDefault();
        load({ q: search.trim() });
    }

    const filtered = filters.q !== '';

    return (
        <>
            <Head title="Tasks" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Tasks</h1>
                    <p className="text-body text-neutral-600">Do a task, send your proof, and get paid once the advertiser approves it.</p>
                </div>

                {!blockedReason && (
                    <div className="flex flex-wrap items-end gap-3">
                        <form onSubmit={handleSearch} className="flex flex-1 gap-2" role="search">
                            <label htmlFor="task-search" className="sr-only">
                                Search tasks
                            </label>
                            <input
                                id="task-search"
                                type="search"
                                maxLength={100}
                                placeholder="Search tasks"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                className="focus-ring block w-full max-w-sm rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                            />
                            <Button type="submit" variant="secondary">
                                Search
                            </Button>
                        </form>
                        <div>
                            <label htmlFor="task-sort" className="text-caption block text-neutral-500">
                                Sort by
                            </label>
                            <select
                                id="task-sort"
                                value={filters.sort}
                                onChange={(e) => load({ sort: e.target.value as TaskSort })}
                                className="focus-ring mt-1 block rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                            >
                                {(Object.keys(sortLabels) as TaskSort[]).map((value) => (
                                    <option key={value} value={value}>
                                        {sortLabels[value]}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>
                )}

                {blockedReason ? (
                    <p className="text-body max-w-lg rounded-lg border border-neutral-200 bg-white p-6 text-neutral-600">{blockedReason}</p>
                ) : tasks.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">
                        {filtered ? 'No tasks match your search.' : 'There are no tasks for you right now. Check back later.'}
                    </p>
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

                {pagination && pagination.lastPage > 1 && (
                    <nav className="text-body-sm flex items-center justify-between text-neutral-700" aria-label="Task pages">
                        {pagination.prevUrl ? (
                            <Link href={pagination.prevUrl} preserveScroll className="focus-ring rounded-sm text-brand-700">
                                &larr; Previous
                            </Link>
                        ) : (
                            <span />
                        )}
                        <span>
                            Page {pagination.page} of {pagination.lastPage} &middot; {pagination.total} tasks
                        </span>
                        {pagination.nextUrl ? (
                            <Link href={pagination.nextUrl} preserveScroll className="focus-ring rounded-sm text-brand-700">
                                Next &rarr;
                            </Link>
                        ) : (
                            <span />
                        )}
                    </nav>
                )}
            </div>
        </>
    );
}

Tasks.layout = (page: ReactElement) => <AppLayout pageTitle="Tasks">{page as ReactNode}</AppLayout>;
