import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';
import { ticketStatusTones } from '@/types/support';
import type { TicketSummary } from '@/types/support';

interface SupportIndexProps {
    tickets: TicketSummary[];
    canOpen: boolean;
    blockedReason: string | null;
}

export default function SupportIndex({ tickets, canOpen, blockedReason }: SupportIndexProps) {
    return (
        <>
            <Head title="Support" />

            <div className="max-w-3xl space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="space-y-2">
                        <h1 className="text-h1 text-neutral-900">Support</h1>
                        <p className="text-body text-neutral-600">
                            Tell us about a problem with a task, a payment, a deposit or your account. Our team replies here and we let you know when
                            they do.
                        </p>
                        <p className="text-body-sm text-neutral-500">
                            Quick answers to common questions are on the{' '}
                            <Link href="/help" className="focus-ring rounded-sm text-brand-700 underline">
                                Help page
                            </Link>
                            .
                        </p>
                    </div>
                    {canOpen && (
                        <Button asChild>
                            <Link href="/support/new">New request</Link>
                        </Button>
                    )}
                </div>

                {!canOpen && blockedReason && (
                    <p className="text-body-sm rounded-md border border-neutral-200 bg-white px-4 py-3 text-neutral-600" role="status">
                        {blockedReason}
                    </p>
                )}

                <section className="space-y-3" aria-labelledby="requests-heading">
                    <h2 id="requests-heading" className="text-h4 text-neutral-900">
                        Your requests
                    </h2>

                    {tickets.length === 0 ? (
                        <p className="text-body-sm rounded-md border border-neutral-200 bg-white p-6 text-neutral-500">
                            You haven't asked for help yet.
                        </p>
                    ) : (
                        <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                            {tickets.map((ticket) => (
                                <li key={ticket.id}>
                                    <Link
                                        href={`/support/${ticket.id}`}
                                        className="focus-ring flex flex-wrap items-start justify-between gap-3 p-4 hover:bg-neutral-50"
                                    >
                                        <div className="min-w-0 space-y-1">
                                            <p className="text-body truncate font-medium text-neutral-900">{ticket.subject}</p>
                                            <p className="text-body-sm text-neutral-600">
                                                {ticket.categoryLabel} &middot; request {ticket.reference} &middot; last update{' '}
                                                {formatDate(ticket.updatedAt)}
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
                </section>
            </div>
        </>
    );
}

SupportIndex.layout = (page: ReactElement) => <AppLayout pageTitle="Support">{page as ReactNode}</AppLayout>;
