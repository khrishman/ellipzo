import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';
import { ticketStatusTones } from '@/types/support';
import type { LinkedItem, TicketSummary } from '@/types/support';

interface Message {
    id: string;
    fromStaff: boolean;
    author: string;
    body: string;
    createdAt: string | null;
    attachmentUrl: string | null;
}

interface SupportShowProps {
    ticket: TicketSummary & {
        linked: LinkedItem | null;
        closedAt: string | null;
        canReply: boolean;
        canClose: boolean;
        reopenUntil: string | null;
    };
    messages: Message[];
    maxMessageLength: number;
    maxAttachmentKilobytes: number;
}

export default function SupportShow({ ticket, messages, maxMessageLength, maxAttachmentKilobytes }: SupportShowProps) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [closing, setClosing] = useState(false);
    const [fileInputKey, setFileInputKey] = useState(0);
    const form = useForm<{ message: string; attachment: File | null }>({ message: '', attachment: null });

    function handleReply(event: FormEvent) {
        event.preventDefault();
        form.post(`/support/${ticket.id}/reply`, {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                form.reset();
                setFileInputKey((key) => key + 1);
            },
        });
    }

    function handleClose() {
        setClosing(true);
        router.post(`/support/${ticket.id}/close`, {}, { preserveScroll: true, onFinish: () => setClosing(false) });
    }

    const isClosed = ticket.status === 'closed';

    return (
        <>
            <Head title={ticket.subject} />

            <div className="max-w-3xl space-y-6">
                <div className="space-y-2">
                    <Link href="/support" className="text-body-sm focus-ring rounded-sm text-brand-700 underline">
                        Back to Support
                    </Link>
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <h1 className="text-h2 text-neutral-900">{ticket.subject}</h1>
                        <span className={cn('text-caption inline-flex rounded-full px-2 py-0.5 font-medium', ticketStatusTones[ticket.status])}>
                            {ticket.statusLabel}
                        </span>
                    </div>
                    <p className="text-body-sm text-neutral-600">
                        {ticket.categoryLabel} &middot; request {ticket.reference} &middot; opened {formatDate(ticket.createdAt)}
                    </p>
                    {ticket.linked && (
                        <p className="text-body-sm text-neutral-600">
                            About:{' '}
                            {ticket.linked.url ? (
                                <Link href={ticket.linked.url} className="focus-ring rounded-sm text-brand-700 underline">
                                    {ticket.linked.label}
                                </Link>
                            ) : (
                                ticket.linked.label
                            )}
                        </p>
                    )}
                </div>

                {errors?.support && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {errors.support}
                    </p>
                )}

                <ol className="space-y-3" aria-label="Messages">
                    {messages.map((message) => (
                        <li
                            key={message.id}
                            className={cn(
                                'rounded-lg border p-4',
                                message.fromStaff ? 'border-brand-200 bg-brand-50' : 'border-neutral-200 bg-white',
                            )}
                        >
                            <p className="text-caption text-neutral-500">
                                <span className="font-semibold text-neutral-700">{message.author}</span> &middot; {formatDate(message.createdAt)}
                            </p>
                            <p className="text-body mt-2 break-words whitespace-pre-line text-neutral-900">{message.body}</p>
                            {message.attachmentUrl && (
                                <p className="text-body-sm mt-2">
                                    <a
                                        href={message.attachmentUrl}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="focus-ring rounded-sm text-brand-700 underline"
                                    >
                                        View screenshot
                                    </a>
                                </p>
                            )}
                        </li>
                    ))}
                </ol>

                {ticket.canReply ? (
                    <form onSubmit={handleReply} className="space-y-4 rounded-lg border border-neutral-200 bg-white p-6">
                        <h2 className="text-h4 text-neutral-900">{isClosed ? 'Still need help?' : 'Reply'}</h2>
                        {isClosed && ticket.reopenUntil && (
                            <p className="text-body-sm text-neutral-600">
                                This request is closed. Replying opens it again (you can do this until {formatDate(ticket.reopenUntil)}).
                            </p>
                        )}
                        <div>
                            <label htmlFor="message" className="text-label block text-neutral-700">
                                Message
                            </label>
                            <textarea
                                id="message"
                                required
                                rows={4}
                                maxLength={maxMessageLength}
                                value={form.data.message}
                                onChange={(e) => form.setData('message', e.target.value)}
                                aria-invalid={form.errors.message ? 'true' : undefined}
                                className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                            />
                            {form.errors.message && <p className="text-body-sm mt-1.5 text-danger-text">{form.errors.message}</p>}
                        </div>
                        <div>
                            <label htmlFor="attachment" className="text-label block text-neutral-700">
                                Screenshot (optional)
                            </label>
                            <input
                                key={fileInputKey}
                                id="attachment"
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                onChange={(e) => form.setData('attachment', e.target.files?.[0] ?? null)}
                                className="focus-ring mt-1.5 block w-full text-sm text-neutral-700"
                            />
                            <p className="text-caption mt-1.5 text-neutral-500">
                                JPG, PNG or WebP, up to {Math.round(maxAttachmentKilobytes / 1024)} MB.
                            </p>
                            {form.errors.attachment && <p className="text-body-sm mt-1.5 text-danger-text">{form.errors.attachment}</p>}
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Button type="submit" isLoading={form.processing}>
                                Send reply
                            </Button>
                            {ticket.canClose && (
                                <Button type="button" variant="secondary" isLoading={closing} onClick={handleClose}>
                                    Mark as solved
                                </Button>
                            )}
                        </div>
                    </form>
                ) : (
                    <p className="text-body-sm rounded-md border border-neutral-200 bg-white p-4 text-neutral-600">
                        This request is closed.{' '}
                        <Link href="/support/new" className="focus-ring rounded-sm text-brand-700 underline">
                            Open a new request
                        </Link>{' '}
                        if you still need help.
                    </p>
                )}
            </div>
        </>
    );
}

SupportShow.layout = (page: ReactElement) => <AppLayout pageTitle="Support">{page as ReactNode}</AppLayout>;
