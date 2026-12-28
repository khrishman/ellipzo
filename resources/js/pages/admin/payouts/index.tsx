import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AdminLayout from '@/layouts/admin-layout';

interface MoneyAmount {
    atomic: string;
    formatted: string;
    currency: string;
}

interface QueueItem {
    id: string;
    user: { id: number | null; name: string | null; email: string | null };
    methodLabel: string;
    payoutMode: 'automatic' | 'manual';
    payoutCurrency: string | null;
    destination: string;
    amount: MoneyAmount;
    status: 'pending' | 'processing' | 'paid' | 'rejected' | 'cancelled';
    statusLabel: string;
    requestedAt: string | null;
    paidAt: string | null;
    claimedBy: string | null;
    claimedAt: string | null;
    claimExpired: boolean;
    claimedByViewer: boolean;
    isViewersOwn: boolean;
    processedBy: string | null;
    reviewReason: string | null;
    heldForReview: boolean;
    reviewClearedBy: string | null;
    reference: string | null;
    payoutAmount: string | null;
    rejectionReason: string | null;
    fee?: MoneyAmount;
    amountToSend?: MoneyAmount;
    networkLabel?: string | null;
    referenceUrl?: string | null;
}

interface PayoutQueueProps {
    withdrawals: QueueItem[];
    filter: string;
    filters: string[];
    canProcess: boolean;
}

const dateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

function formatDate(iso: string | null): string {
    return iso ? dateFormatter.format(new Date(iso)) : '';
}

const filterLabels: Record<string, string> = {
    open: 'Open',
    paid: 'Paid',
    rejected: 'Rejected',
    cancelled: 'Cancelled',
    all: 'All',
};

function PayForm({ item, onDone }: { item: QueueItem; onDone: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ reference: '', payout_amount: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        post(`/admin/payouts/${item.id}/paid`, { preserveScroll: true, onSuccess: onDone });
    }

    return (
        <form onSubmit={submit} className="mt-3 space-y-3 rounded-md border border-neutral-200 p-3">
            {item.networkLabel ? (
                <div className="text-body-sm rounded-md border border-warning-border bg-warning-bg p-3 text-neutral-800" data-testid="crypto-send">
                    <p>
                        Send{' '}
                        <span className="font-semibold">
                            {(item.amountToSend ?? item.amount).formatted} {item.payoutCurrency}
                        </span>{' '}
                        on <span className="font-semibold">{item.networkLabel}</span> to:
                    </p>
                    <p className="mt-1 font-mono text-sm font-semibold break-all text-neutral-900">{item.destination}</p>
                    {item.fee && Number(item.fee.formatted) > 0 && (
                        <p className="text-caption mt-1 text-neutral-700">
                            The user asked for {item.amount.formatted} {item.amount.currency}; the {item.fee.formatted} {item.fee.currency} fee stays
                            with Ellipzo. Send one transfer for this withdrawal only, then record its transaction hash here.
                        </p>
                    )}
                </div>
            ) : (
                <p className="text-body-sm text-neutral-700">
                    Send {(item.amountToSend ?? item.amount).formatted} {item.amount.currency}
                    {item.payoutMode === 'manual' && item.payoutCurrency ? ` (in ${item.payoutCurrency})` : ''} to {item.methodLabel}{' '}
                    {item.destination}, then record it here.
                </p>
            )}
            <div>
                <label htmlFor={`reference-${item.id}`} className="text-label block text-neutral-700">
                    {item.networkLabel ? 'Transaction hash' : 'Provider transaction reference'}
                </label>
                <input
                    id={`reference-${item.id}`}
                    required
                    value={data.reference}
                    onChange={(e) => setData('reference', e.target.value)}
                    className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                />
                {errors.reference && <p className="text-body-sm mt-1.5 text-danger-text">{errors.reference}</p>}
            </div>
            {item.payoutMode === 'manual' && (
                <div>
                    <label htmlFor={`payout-amount-${item.id}`} className="text-label block text-neutral-700">
                        Amount actually sent ({item.payoutCurrency})
                    </label>
                    <input
                        id={`payout-amount-${item.id}`}
                        required
                        inputMode="decimal"
                        value={data.payout_amount}
                        onChange={(e) => setData('payout_amount', e.target.value)}
                        className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                    />
                    {errors.payout_amount && <p className="text-body-sm mt-1.5 text-danger-text">{errors.payout_amount}</p>}
                </div>
            )}
            <Button type="submit" variant="success" size="sm" isLoading={processing}>
                Mark as paid
            </Button>
        </form>
    );
}

function RejectForm({ item, onDone }: { item: QueueItem; onDone: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ reason: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        post(`/admin/payouts/${item.id}/reject`, { preserveScroll: true, onSuccess: onDone });
    }

    return (
        <form onSubmit={submit} className="mt-3 space-y-3 rounded-md border border-neutral-200 p-3">
            <div>
                <label htmlFor={`reason-${item.id}`} className="text-label block text-neutral-700">
                    Reason (the user sees this)
                </label>
                <input
                    id={`reason-${item.id}`}
                    required
                    minLength={5}
                    maxLength={255}
                    value={data.reason}
                    onChange={(e) => setData('reason', e.target.value)}
                    className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                />
                {errors.reason && <p className="text-body-sm mt-1.5 text-danger-text">{errors.reason}</p>}
            </div>
            <Button type="submit" variant="danger" size="sm" isLoading={processing}>
                Reject and return funds
            </Button>
        </form>
    );
}

function ClearReviewForm({ item, onDone }: { item: QueueItem; onDone: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ note: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        post(`/admin/payouts/${item.id}/clear-review`, { preserveScroll: true, onSuccess: onDone });
    }

    return (
        <form onSubmit={submit} className="mt-3 space-y-3 rounded-md border border-neutral-200 p-3">
            <div>
                <label htmlFor={`note-${item.id}`} className="text-label block text-neutral-700">
                    Why it's fine to pay (kept in the audit log)
                </label>
                <input
                    id={`note-${item.id}`}
                    required
                    minLength={5}
                    maxLength={255}
                    value={data.note}
                    onChange={(e) => setData('note', e.target.value)}
                    className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                />
                {errors.note && <p className="text-body-sm mt-1.5 text-danger-text">{errors.note}</p>}
            </div>
            <Button type="submit" size="sm" isLoading={processing}>
                Clear hold
            </Button>
        </form>
    );
}

export default function PayoutQueue({ withdrawals, filter, filters, canProcess }: PayoutQueueProps) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [openForm, setOpenForm] = useState<{ id: string; kind: 'pay' | 'reject' | 'clear' } | null>(null);
    const [claimingId, setClaimingId] = useState<string | null>(null);

    function claim(id: string) {
        setClaimingId(id);
        router.post(`/admin/payouts/${id}/claim`, {}, { preserveScroll: true, onFinish: () => setClaimingId(null) });
    }

    function changeFilter(value: string) {
        router.get('/admin/payouts', value === 'open' ? {} : { status: value }, { preserveScroll: true });
    }

    return (
        <>
            <Head title="Payouts" />
            <div className="space-y-6">
                <div>
                    <h1 className="text-h1 text-neutral-900">Payouts</h1>
                    <p className="text-body mt-1 text-neutral-600">
                        Claim a request before paying it, so nobody else pays it too. For manual methods, send the money first, then record the
                        provider reference.
                    </p>
                </div>

                <div className="flex flex-wrap gap-2" role="group" aria-label="Filter by status">
                    {filters.map((value) => (
                        <Button key={value} size="sm" variant={value === filter ? 'primary' : 'secondary'} onClick={() => changeFilter(value)}>
                            {filterLabels[value] ?? value}
                        </Button>
                    ))}
                </div>

                {errors?.withdrawal && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {errors.withdrawal}
                    </p>
                )}

                {withdrawals.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">Nothing here.</p>
                ) : (
                    <ul className="space-y-3">
                        {withdrawals.map((item) => {
                            const isOpen = item.status === 'pending' || item.status === 'processing';
                            const claimable =
                                canProcess &&
                                !item.isViewersOwn &&
                                (item.status === 'pending' || (item.status === 'processing' && item.claimExpired && !item.claimedByViewer));
                            const canFinish = canProcess && item.status === 'processing' && item.claimedByViewer && !item.heldForReview;
                            const canClearReview = canProcess && !item.isViewersOwn && isOpen && item.heldForReview;
                            const canReject =
                                canProcess &&
                                !item.isViewersOwn &&
                                isOpen &&
                                (item.status === 'pending' || item.claimedByViewer || item.claimExpired);

                            return (
                                <li key={item.id} className="rounded-lg border border-neutral-200 bg-white p-4">
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div className="space-y-1">
                                            <p className="text-body font-medium text-neutral-900">
                                                {item.amount.formatted} {item.amount.currency} &middot; {item.methodLabel} ({item.payoutMode})
                                                &middot; {item.destination}
                                            </p>
                                            <p className="text-body-sm text-neutral-600">
                                                {item.user.name} ({item.user.email}) &middot; requested {formatDate(item.requestedAt)}
                                            </p>
                                            <p className="text-body-sm text-neutral-600">
                                                {item.statusLabel}
                                                {item.claimedBy && item.status === 'processing' && (
                                                    <>
                                                        {' '}
                                                        by {item.claimedByViewer ? 'you' : item.claimedBy}
                                                        {item.claimExpired && ' (claim expired)'}
                                                    </>
                                                )}
                                                {item.processedBy && !isOpen && <> by {item.processedBy}</>}
                                            </p>
                                            {item.reference && (
                                                <p className="text-caption text-neutral-500">
                                                    {item.referenceUrl ? (
                                                        <a
                                                            href={item.referenceUrl}
                                                            target="_blank"
                                                            rel="noopener noreferrer"
                                                            className="focus-ring rounded-sm break-all text-brand-700 underline"
                                                        >
                                                            Transaction {item.reference}
                                                        </a>
                                                    ) : (
                                                        <>Reference {item.reference}</>
                                                    )}
                                                    {item.payoutAmount && <> &middot; sent {item.payoutAmount}</>}
                                                </p>
                                            )}
                                            {item.rejectionReason && <p className="text-body-sm text-danger-text">Reason: {item.rejectionReason}</p>}
                                            {item.heldForReview && item.reviewReason && (
                                                <p className="text-body-sm font-medium text-danger-text" role="status">
                                                    Held for review: {item.reviewReason}
                                                </p>
                                            )}
                                            {!item.heldForReview && item.reviewReason && item.reviewClearedBy && (
                                                <p className="text-caption text-neutral-500">
                                                    Hold cleared by {item.reviewClearedBy}: {item.reviewReason}
                                                </p>
                                            )}
                                            {item.isViewersOwn && isOpen && (
                                                <p className="text-caption text-neutral-500">This is your own request.</p>
                                            )}
                                        </div>
                                        <div className="flex flex-wrap gap-2">
                                            {claimable && (
                                                <Button size="sm" isLoading={claimingId === item.id} onClick={() => claim(item.id)}>
                                                    Claim
                                                </Button>
                                            )}
                                            {canClearReview && (
                                                <Button size="sm" variant="secondary" onClick={() => setOpenForm({ id: item.id, kind: 'clear' })}>
                                                    Clear hold
                                                </Button>
                                            )}
                                            {canFinish && (
                                                <Button size="sm" variant="success" onClick={() => setOpenForm({ id: item.id, kind: 'pay' })}>
                                                    Mark paid
                                                </Button>
                                            )}
                                            {canReject && (
                                                <Button size="sm" variant="danger-ghost" onClick={() => setOpenForm({ id: item.id, kind: 'reject' })}>
                                                    Reject
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                    {openForm?.id === item.id && openForm.kind === 'pay' && <PayForm item={item} onDone={() => setOpenForm(null)} />}
                                    {openForm?.id === item.id && openForm.kind === 'reject' && (
                                        <RejectForm item={item} onDone={() => setOpenForm(null)} />
                                    )}
                                    {openForm?.id === item.id && openForm.kind === 'clear' && (
                                        <ClearReviewForm item={item} onDone={() => setOpenForm(null)} />
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
        </>
    );
}

PayoutQueue.layout = (page: ReactElement) => <AdminLayout pageTitle="Payouts">{page as ReactNode}</AdminLayout>;
