import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AdminLayout from '@/layouts/admin-layout';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';
import { ticketStatusTones } from '@/types/support';
import type { LinkedItem } from '@/types/support';

import type { StaffTicket } from './index';

interface StaffMessage {
    id: string;
    kind: 'user' | 'staff' | 'note';
    author: string | null;
    body: string;
    createdAt: string | null;
    attachmentUrl: string | null;
}

interface SupportTicketPageProps {
    ticket: StaffTicket & {
        linked: LinkedItem | null;
        closedAt: string | null;
        closedBy: string | null;
        userSince: string | null;
        otherTickets: number;
    };
    messages: StaffMessage[];
    canRespond: boolean;
    maxMessageLength: number;
    maxAttachmentKilobytes: number;
}

const textareaClass = 'focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900';

const messageStyles: Record<StaffMessage['kind'], string> = {
    user: 'border-neutral-200 bg-white',
    staff: 'border-brand-200 bg-brand-50',
    note: 'border-warning-border bg-warning-bg',
};

export default function SupportTicketPage({ ticket, messages, canRespond, maxMessageLength, maxAttachmentKilobytes }: SupportTicketPageProps) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [busy, setBusy] = useState<'assign' | 'close' | null>(null);
    const [fileInputKey, setFileInputKey] = useState(0);
    const replyForm = useForm<{ message: string; attachment: File | null }>({ message: '', attachment: null });
    const noteForm = useForm<{ note: string }>({ note: '' });

    const canAct = canRespond && !ticket.isViewersOwn;
    const isClosed = ticket.status === 'closed';

    function act(kind: 'assign' | 'close') {
        setBusy(kind);
        router.post(`/admin/support/${ticket.id}/${kind}`, {}, { preserveScroll: true, onFinish: () => setBusy(null) });
    }

    function sendReply(event: FormEvent) {
        event.preventDefault();
        replyForm.post(`/admin/support/${ticket.id}/reply`, {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                replyForm.reset();
                setFileInputKey((key) => key + 1);
            },
        });
    }

    function sendNote(event: FormEvent) {
        event.preventDefault();
        noteForm.post(`/admin/support/${ticket.id}/note`, { preserveScroll: true, onSuccess: () => noteForm.reset() });
    }

    return (
        <>
            <Head title={`Support ${ticket.reference}`} />
            <div className="max-w-4xl space-y-6">
                <div className="space-y-2">
                    <Link href="/admin/support" className="text-body-sm focus-ring rounded-sm text-brand-700 underline">
                        Back to the support queue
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
                </div>

                <dl className="text-body-sm grid grid-cols-1 gap-3 rounded-lg border border-neutral-200 bg-white p-4 sm:grid-cols-2">
                    <div>
                        <dt className="text-caption text-neutral-500">User</dt>
                        <dd className="text-neutral-900">
                            {ticket.user.name} ({ticket.user.email})
                        </dd>
                        <dd className="text-caption text-neutral-500">
                            Member since {formatDate(ticket.userSince)} &middot; {ticket.otherTickets} other{' '}
                            {ticket.otherTickets === 1 ? 'request' : 'requests'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-caption text-neutral-500">Assigned to</dt>
                        <dd className="text-neutral-900">
                            {ticket.assignedTo ? (ticket.assignedToViewer ? 'You' : ticket.assignedTo) : 'Nobody yet'}
                        </dd>
                        {isClosed && ticket.closedBy && (
                            <dd className="text-caption text-neutral-500">
                                Closed by {ticket.closedBy} on {formatDate(ticket.closedAt)}
                            </dd>
                        )}
                    </div>
                    {ticket.linked && (
                        <div className="sm:col-span-2">
                            <dt className="text-caption text-neutral-500">About</dt>
                            <dd className="text-neutral-900">
                                {ticket.linked.url ? (
                                    <Link href={ticket.linked.url} className="focus-ring rounded-sm text-brand-700 underline">
                                        {ticket.linked.label}
                                    </Link>
                                ) : (
                                    ticket.linked.label
                                )}
                            </dd>
                        </div>
                    )}
                </dl>

                {ticket.isViewersOwn && (
                    <p className="text-body-sm rounded-md border border-neutral-200 bg-white px-4 py-3 text-neutral-600" role="status">
                        This is your own request, so another staff member needs to answer it.
                    </p>
                )}

                {errors?.support && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {errors.support}
                    </p>
                )}

                {canAct && (
                    <div className="flex flex-wrap gap-2">
                        {!isClosed && !ticket.assignedToViewer && (
                            <Button size="sm" isLoading={busy === 'assign'} onClick={() => act('assign')}>
                                Assign to me
                            </Button>
                        )}
                        {!isClosed && (
                            <Button size="sm" variant="secondary" isLoading={busy === 'close'} onClick={() => act('close')}>
                                Close request
                            </Button>
                        )}
                    </div>
                )}

                <ol className="space-y-3" aria-label="Messages">
                    {messages.map((message) => (
                        <li key={message.id} className={cn('rounded-lg border p-4', messageStyles[message.kind])}>
                            <p className="text-caption text-neutral-500">
                                <span className="font-semibold text-neutral-700">
                                    {message.kind === 'user' ? `${message.author ?? 'User'} (user)` : message.author}
                                </span>
                                {message.kind === 'note' && ' · internal note, the user cannot see this'}
                                {' · '}
                                {formatDate(message.createdAt)}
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

                {canAct && (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                        <form onSubmit={sendReply} className="space-y-3 rounded-lg border border-neutral-200 bg-white p-4">
                            <h2 className="text-h4 text-neutral-900">Reply to the user</h2>
                            {isClosed && <p className="text-caption text-neutral-500">Replying opens this request again.</p>}
                            <div>
                                <label htmlFor="reply" className="text-label block text-neutral-700">
                                    Message (the user sees this)
                                </label>
                                <textarea
                                    id="reply"
                                    required
                                    rows={5}
                                    maxLength={maxMessageLength}
                                    value={replyForm.data.message}
                                    onChange={(e) => replyForm.setData('message', e.target.value)}
                                    className={textareaClass}
                                />
                                {replyForm.errors.message && <p className="text-body-sm mt-1.5 text-danger-text">{replyForm.errors.message}</p>}
                            </div>
                            <div>
                                <label htmlFor="reply-attachment" className="text-label block text-neutral-700">
                                    Screenshot (optional)
                                </label>
                                <input
                                    key={fileInputKey}
                                    id="reply-attachment"
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    onChange={(e) => replyForm.setData('attachment', e.target.files?.[0] ?? null)}
                                    className="focus-ring mt-1.5 block w-full text-sm text-neutral-700"
                                />
                                <p className="text-caption mt-1.5 text-neutral-500">
                                    JPG, PNG or WebP, up to {Math.round(maxAttachmentKilobytes / 1024)} MB.
                                </p>
                                {replyForm.errors.attachment && <p className="text-body-sm mt-1.5 text-danger-text">{replyForm.errors.attachment}</p>}
                            </div>
                            <Button type="submit" size="sm" isLoading={replyForm.processing}>
                                Send reply
                            </Button>
                        </form>

                        <form onSubmit={sendNote} className="space-y-3 rounded-lg border border-neutral-200 bg-white p-4">
                            <h2 className="text-h4 text-neutral-900">Internal note</h2>
                            <div>
                                <label htmlFor="note" className="text-label block text-neutral-700">
                                    Note (staff only)
                                </label>
                                <textarea
                                    id="note"
                                    required
                                    rows={5}
                                    maxLength={maxMessageLength}
                                    value={noteForm.data.note}
                                    onChange={(e) => noteForm.setData('note', e.target.value)}
                                    className={textareaClass}
                                />
                                {noteForm.errors.note && <p className="text-body-sm mt-1.5 text-danger-text">{noteForm.errors.note}</p>}
                            </div>
                            <Button type="submit" size="sm" variant="secondary" isLoading={noteForm.processing}>
                                Add note
                            </Button>
                        </form>
                    </div>
                )}
            </div>
        </>
    );
}

SupportTicketPage.layout = (page: ReactElement) => <AdminLayout pageTitle="Support">{page as ReactNode}</AdminLayout>;
