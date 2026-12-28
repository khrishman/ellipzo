import { Head, Link, router } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AdminLayout from '@/layouts/admin-layout';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';
import { ticketStatusTones } from '@/types/support';
import type { TicketStatus } from '@/types/support';

export interface StaffTicket {
    id: string;
    reference: string;
    subject: string;
    category: string;
    categoryLabel: string;
    status: TicketStatus;
    statusLabel: string;
    user: { id: number | null; name: string | null; email: string | null };
    assignedTo: string | null;
    assignedToViewer: boolean;
    isViewersOwn: boolean;
    createdAt: string | null;
    updatedAt: string | null;
    lastUserMessageAt: string | null;
    waitingSince: string | null;
    waitingHours: number | null;
}

interface SupportQueueProps {
    tickets: StaffTicket[];
    filter: string;
    filters: string[];
    openCount: number;
    canRespond: boolean;
}

const filterLabels: Record<string, string> = {
    open: 'Needs a reply',
    mine: 'Assigned to me',
    answered: 'Waiting for user',
    closed: 'Closed',
    all: 'All',
};

function waitingText(hours: number): string {
    if (hours < 1) {
        return 'under an hour';
    }

    if (hours < 48) {
        return `${hours} ${hours === 1 ? 'hour' : 'hours'}`;
    }

    return `${Math.floor(hours / 24)} days`;
}

export default function SupportQueue({ tickets, filter, filters, openCount }: SupportQueueProps) {
    function changeFilter(value: string) {
        router.get('/admin/support', value === 'open' ? {} : { status: value }, { preserveScroll: true });
    }

    return (
        <>
            <Head title="Support" />
            <div className="space-y-6">
                <div>
                    <h1 className="text-h1 text-neutral-900">Support</h1>
                    <p className="text-body mt-1 text-neutral-600">
                        {openCount === 0
                            ? 'No requests need a reply right now.'
                            : `${openCount} ${openCount === 1 ? 'request needs' : 'requests need'} a reply.`}{' '}
                        Assign a request to yourself before answering, so others know you have it.
                    </p>
                </div>

                <div className="flex flex-wrap gap-2" role="group" aria-label="Filter requests">
                    {filters.map((value) => (
                        <Button key={value} size="sm" variant={value === filter ? 'primary' : 'secondary'} onClick={() => changeFilter(value)}>
                            {filterLabels[value] ?? value}
                        </Button>
                    ))}
                </div>

                {tickets.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">Nothing here.</p>
                ) : (
                    <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                        {tickets.map((ticket) => (
                            <li key={ticket.id}>
                                <Link
                                    href={`/admin/support/${ticket.id}`}
                                    className="focus-ring flex flex-wrap items-start justify-between gap-3 p-4 hover:bg-neutral-50"
                                >
                                    <div className="min-w-0 space-y-1">
                                        <p className="text-body truncate font-medium text-neutral-900">{ticket.subject}</p>
                                        <p className="text-body-sm text-neutral-600">
                                            {ticket.user.name} ({ticket.user.email}) &middot; {ticket.categoryLabel} &middot; {ticket.reference}
                                        </p>
                                        <p className="text-caption text-neutral-500">
                                            {ticket.waitingHours !== null
                                                ? `Waiting ${waitingText(ticket.waitingHours)}`
                                                : `Last update ${formatDate(ticket.updatedAt)}`}
                                            {' · '}
                                            {ticket.assignedTo
                                                ? `Assigned to ${ticket.assignedToViewer ? 'you' : ticket.assignedTo}`
                                                : 'Not assigned'}
                                            {ticket.isViewersOwn && ' · your own request'}
                                        </p>
                                    </div>
                                    <span
                                        className={cn(
                                            'text-caption inline-flex shrink-0 rounded-full px-2 py-0.5 font-medium',
                                            ticketStatusTones[ticket.status],
                                        )}
                                    >
                                        {ticket.statusLabel}
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

SupportQueue.layout = (page: ReactElement) => <AdminLayout pageTitle="Support">{page as ReactNode}</AdminLayout>;
