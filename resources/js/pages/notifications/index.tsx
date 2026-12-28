import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';

export interface NotificationItem {
    id: string;
    type: string;
    group: string | null;
    title: string;
    body: string;
    detail: string | null;
    url: string;
    readAt: string | null;
    createdAt: string | null;
}

interface NotificationsProps {
    items: NotificationItem[];
    pagination: {
        currentPage: number;
        lastPage: number;
        total: number;
        previousPageUrl: string | null;
        nextPageUrl: string | null;
    };
    unreadCount: number;
}

export default function Notifications({ items, pagination, unreadCount }: NotificationsProps) {
    return (
        <>
            <Head title="Notifications" />

            <div className="max-w-3xl space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-h2 text-neutral-900">Notifications</h1>
                        <p className="text-body-sm mt-1 text-neutral-500">
                            {unreadCount > 0 ? `${unreadCount} unread.` : 'You have read everything.'}{' '}
                            <Link href="/settings/notifications" className="focus-ring rounded-sm text-brand-700 underline">
                                Choose which ones also come by email
                            </Link>
                        </p>
                    </div>
                    {unreadCount > 0 && (
                        <Button asChild variant="secondary" size="sm">
                            <Link href="/notifications/read-all" method="post" as="button" preserveScroll>
                                Mark all as read
                            </Link>
                        </Button>
                    )}
                </div>

                {items.length === 0 ? (
                    <p className="text-body-sm rounded-md border border-neutral-200 bg-white p-6 text-neutral-500">
                        Nothing yet. We'll let you know here when a task is reviewed, a payout is sent or a deposit is checked.
                    </p>
                ) : (
                    <ul className="divide-y divide-neutral-200 overflow-hidden rounded-md border border-neutral-200 bg-white">
                        {items.map((item) => {
                            const unread = item.readAt === null;

                            return (
                                <li key={item.id} className={cn(unread && 'bg-brand-50')}>
                                    <Link
                                        href={`/notifications/${item.id}/open`}
                                        method="post"
                                        as="button"
                                        className="focus-ring block w-full px-4 py-3 text-left hover:bg-neutral-50"
                                    >
                                        <span className="flex items-start gap-3">
                                            <span
                                                aria-hidden="true"
                                                className={cn('mt-2 size-2 shrink-0 rounded-full', unread ? 'bg-brand-600' : 'bg-transparent')}
                                            />
                                            <span className="min-w-0 flex-1">
                                                <span className="flex flex-wrap items-baseline justify-between gap-x-3">
                                                    <span className={cn('text-body-sm text-neutral-900', unread && 'font-semibold')}>
                                                        {item.title}
                                                        {unread && <span className="sr-only"> (unread)</span>}
                                                    </span>
                                                    {item.createdAt && (
                                                        <time dateTime={item.createdAt} className="text-caption shrink-0 text-neutral-500">
                                                            {formatDate(item.createdAt)}
                                                        </time>
                                                    )}
                                                </span>
                                                <span className="text-body-sm mt-0.5 block text-neutral-600">{item.body}</span>
                                                {item.detail && <span className="text-body-sm mt-1 block text-neutral-500">{item.detail}</span>}
                                            </span>
                                        </span>
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                )}

                {pagination.lastPage > 1 && (
                    <nav className="flex items-center justify-between" aria-label="Pagination">
                        {pagination.previousPageUrl ? (
                            <Link href={pagination.previousPageUrl} className="focus-ring text-body-sm rounded-sm text-brand-700 underline">
                                Newer
                            </Link>
                        ) : (
                            <span />
                        )}
                        <span className="text-caption text-neutral-500">
                            Page {pagination.currentPage} of {pagination.lastPage}
                        </span>
                        {pagination.nextPageUrl ? (
                            <Link href={pagination.nextPageUrl} className="focus-ring text-body-sm rounded-sm text-brand-700 underline">
                                Older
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

Notifications.layout = (page: ReactElement) => <AppLayout pageTitle="Notifications">{page as ReactNode}</AppLayout>;
