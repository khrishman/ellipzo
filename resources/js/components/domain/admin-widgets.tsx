import { Link } from '@inertiajs/react';

import { formatDate } from '@/lib/format';
import type { AuditRow, Pagination } from '@/types/admin';

export function roleLabel(role: string | null): string {
    if (!role) {
        return '';
    }
    return role
        .split('-')
        .map((word) => word[0].toUpperCase() + word.slice(1))
        .join(' ');
}

export const inputClass = 'focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900 disabled:opacity-50';

export function StatCard({ label, value, hint, href }: { label: string; value: string | number; hint?: string; href?: string }) {
    const body = (
        <>
            <dt className="text-body-sm text-neutral-500">{label}</dt>
            <dd className="text-h2 mt-1 text-neutral-900">{value}</dd>
            {hint && <dd className="text-caption mt-1 text-neutral-500">{hint}</dd>}
        </>
    );

    if (href) {
        return (
            <Link href={href} className="focus-ring block rounded-lg border border-neutral-200 bg-white p-5 hover:bg-neutral-50">
                <dl>{body}</dl>
            </Link>
        );
    }

    return (
        <div className="rounded-lg border border-neutral-200 bg-white p-5">
            <dl>{body}</dl>
        </div>
    );
}

export function PaginationLinks({ pagination, label }: { pagination: Pagination; label: string }) {
    if (pagination.lastPage <= 1) {
        return <p className="text-caption text-neutral-500">{pagination.total} total</p>;
    }

    return (
        <nav className="flex items-center justify-between gap-3" aria-label={`${label} pages`}>
            <p className="text-caption text-neutral-500">
                Page {pagination.currentPage} of {pagination.lastPage} &middot; {pagination.total} total
            </p>
            <div className="flex gap-2">
                {pagination.previousUrl ? (
                    <Link href={pagination.previousUrl} preserveScroll className="focus-ring text-body-sm rounded-md border border-neutral-300 px-3 py-1">
                        Previous
                    </Link>
                ) : (
                    <span className="text-body-sm rounded-md border border-neutral-200 px-3 py-1 text-neutral-400">Previous</span>
                )}
                {pagination.nextUrl ? (
                    <Link href={pagination.nextUrl} preserveScroll className="focus-ring text-body-sm rounded-md border border-neutral-300 px-3 py-1">
                        Next
                    </Link>
                ) : (
                    <span className="text-body-sm rounded-md border border-neutral-200 px-3 py-1 text-neutral-400">Next</span>
                )}
            </div>
        </nav>
    );
}

function fieldLabel(field: string): string {
    const words = field.replace(/_/g, ' ');
    return words.charAt(0).toUpperCase() + words.slice(1);
}

export function AuditTable({ events, emptyText = 'No staff actions recorded yet.' }: { events: AuditRow[]; emptyText?: string }) {
    return (
        <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
            <table className="w-full text-left text-sm">
                <thead className="border-b border-neutral-200 bg-neutral-50">
                    <tr>
                        <th className="px-4 py-2 font-medium text-neutral-500">When</th>
                        <th className="px-4 py-2 font-medium text-neutral-500">Action</th>
                        <th className="px-4 py-2 font-medium text-neutral-500">On</th>
                        <th className="px-4 py-2 font-medium text-neutral-500">Change</th>
                        <th className="px-4 py-2 font-medium text-neutral-500">Reason</th>
                        <th className="px-4 py-2 font-medium text-neutral-500">By</th>
                    </tr>
                </thead>
                <tbody>
                    {events.length === 0 && (
                        <tr>
                            <td colSpan={6} className="px-4 py-3 text-neutral-500">
                                {emptyText}
                            </td>
                        </tr>
                    )}
                    {events.map((event) => (
                        <tr key={event.id} className="border-b border-neutral-100 align-top last:border-0">
                            <td className="px-4 py-2 whitespace-nowrap text-neutral-600">{formatDate(event.occurredAt)}</td>
                            <td className="px-4 py-2 text-neutral-900">{event.actionLabel}</td>
                            <td className="px-4 py-2 text-neutral-600">
                                <span className="text-caption block text-neutral-500">{event.target.typeLabel}</span>
                                {event.target.href ? (
                                    <Link href={event.target.href} className="focus-ring font-medium text-brand-700 hover:underline">
                                        {event.target.name}
                                    </Link>
                                ) : (
                                    <span>{event.target.name}</span>
                                )}
                                {event.target.detail && <span className="text-caption block text-neutral-500">{event.target.detail}</span>}
                            </td>
                            <td className="px-4 py-2 text-neutral-600">
                                {event.changes.length === 0 ? (
                                    <span className="text-neutral-400">-</span>
                                ) : (
                                    <ul className="space-y-0.5">
                                        {event.changes.map((change) => (
                                            <li key={change.field}>
                                                <span className="text-neutral-500">{fieldLabel(change.field)}:</span>{' '}
                                                {change.before !== null && <span className="line-through">{change.before}</span>}
                                                {change.before !== null && ' → '}
                                                <span className="text-neutral-900">{change.after ?? 'none'}</span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </td>
                            <td className="max-w-xs px-4 py-2 break-words text-neutral-600">{event.reason}</td>
                            <td className="px-4 py-2 text-neutral-600">{event.actor?.name ?? 'Unknown'}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
