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
    mode: 'automatic' | 'manual';
    amount: string;
    currency: string;
    reference: string;
    status: 'pending' | 'processing' | 'awaiting_payment' | 'approved' | 'failed' | 'rejected' | 'cancelled';
    statusLabel: string;
    online: boolean;
    quotedRate: string | null;
    paymentExpiresAt: string | null;
    gatewayStatus: string | null;
    gatewayCheckedAt: string | null;
    gatewayTransactionId: string | null;
    reviewReason: string | null;
    canCheck: boolean;
    requestedAt: string | null;
    approvedAt: string | null;
    hasProof: boolean;
    proofUrl: string | null;
    claimedBy: string | null;
    claimedAt: string | null;
    claimExpired: boolean;
    claimedByViewer: boolean;
    isViewersOwn: boolean;
    processedBy: string | null;
    earlierRejections: number;
    receivedAmount: string | null;
    exchangeRate: string | null;
    rateSource: string | null;
    credited: MoneyAmount | null;
    rejectionReason: string | null;
    networkLabel?: string | null;
    referenceUrl?: string | null;
    usdPegged?: boolean;
    receivingAccount?: string | null;
    canCheckReturns?: boolean;
    returns?: DepositReturnItem[];
}

interface DepositReturnItem {
    id: string;
    kind: 'refund' | 'chargeback';
    kindLabel: string;
    amount: MoneyAmount;
    collected: MoneyAmount;
    owed: MoneyAmount;
    status: 'collected' | 'outstanding' | 'restored';
    statusLabel: string;
}

interface DepositQueueProps {
    deposits: QueueItem[];
    filter: string;
    filters: string[];
    canProcess: boolean;
    defaultRate: string | null;
    owedOnCardReturns?: MoneyAmount;
}

const dateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

function formatDate(iso: string | null): string {
    return iso ? dateFormatter.format(new Date(iso)) : '';
}

const filterLabels: Record<string, string> = {
    open: 'Open',
    awaiting_payment: 'Paying online',
    approved: 'Approved',
    failed: 'Payment not completed',
    rejected: 'Rejected',
    cancelled: 'Cancelled',
    card_returns: 'Card refunds and chargebacks',
    all: 'All',
};

function ApproveForm({ item, defaultRate, onDone }: { item: QueueItem; defaultRate: string | null; onDone: () => void }) {
    // An online payment keeps the rate the advertiser was quoted.
    const rate = item.quotedRate ?? defaultRate;
    const pegged = item.usdPegged === true;
    const { data, setData, post, processing, errors } = useForm({ received_amount: item.amount, exchange_rate: pegged ? '' : (rate ?? '') });

    function submit(event: FormEvent) {
        event.preventDefault();
        post(`/admin/deposits/${item.id}/approve`, { preserveScroll: true, onSuccess: onDone });
    }

    return (
        <form onSubmit={submit} className="mt-3 space-y-3 rounded-md border border-neutral-200 p-3">
            <p className="text-body-sm text-neutral-700">
                {item.online
                    ? `Find this online payment (order ${item.reference}) in the ${item.methodLabel} merchant dashboard first. Approving adds the USD amount to the advertiser's balance.`
                    : item.networkLabel
                      ? `Open transaction ${item.reference} on a ${item.networkLabel} block explorer first. Check that it is confirmed, sent ${item.currency} (not another token) and went to ${item.receivingAccount ?? "Ellipzo's address"}. Approving adds 1 USD per ${item.currency} that arrived.`
                      : `Find ${item.methodLabel} transaction ${item.reference} in the merchant wallet first. Approving adds the USD amount to the advertiser's balance.`}
            </p>
            {item.referenceUrl && (
                <p className="text-body-sm">
                    <a href={item.referenceUrl} target="_blank" rel="noopener noreferrer" className="focus-ring rounded-sm text-brand-700 underline">
                        Open the transaction on the block explorer
                    </a>
                </p>
            )}
            <div>
                <label htmlFor={`received-${item.id}`} className="text-label block text-neutral-700">
                    Amount that arrived ({item.currency})
                </label>
                <input
                    id={`received-${item.id}`}
                    required
                    inputMode="decimal"
                    value={data.received_amount}
                    onChange={(e) => setData('received_amount', e.target.value)}
                    className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                />
                {errors.received_amount && <p className="text-body-sm mt-1.5 text-danger-text">{errors.received_amount}</p>}
            </div>
            {!pegged && (
                <div>
                    <label htmlFor={`rate-${item.id}`} className="text-label block text-neutral-700">
                        Exchange rate ({item.currency} per 1 USD)
                    </label>
                    <input
                        id={`rate-${item.id}`}
                        required={rate === null}
                        inputMode="decimal"
                        value={data.exchange_rate}
                        onChange={(e) => setData('exchange_rate', e.target.value)}
                        className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                    />
                    {errors.exchange_rate && <p className="text-body-sm mt-1.5 text-danger-text">{errors.exchange_rate}</p>}
                </div>
            )}
            <Button type="submit" variant="success" size="sm" isLoading={processing}>
                Approve and add funds
            </Button>
        </form>
    );
}

function RejectForm({ item, onDone }: { item: QueueItem; onDone: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ reason: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        post(`/admin/deposits/${item.id}/reject`, { preserveScroll: true, onSuccess: onDone });
    }

    return (
        <form onSubmit={submit} className="mt-3 space-y-3 rounded-md border border-neutral-200 p-3">
            <div>
                <label htmlFor={`reason-${item.id}`} className="text-label block text-neutral-700">
                    Reason (the advertiser sees this)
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
                Reject deposit
            </Button>
        </form>
    );
}

export default function DepositQueue({ deposits, filter, filters, canProcess, defaultRate, owedOnCardReturns }: DepositQueueProps) {
    const [returnBusyId, setReturnBusyId] = useState<string | null>(null);

    function checkReturns(id: string) {
        setReturnBusyId(id);
        router.post(`/admin/deposits/${id}/returns/check`, {}, { preserveScroll: true, onFinish: () => setReturnBusyId(null) });
    }

    function collectReturn(id: string) {
        setReturnBusyId(id);
        router.post(`/admin/deposit-returns/${id}/collect`, {}, { preserveScroll: true, onFinish: () => setReturnBusyId(null) });
    }

    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [openForm, setOpenForm] = useState<{ id: string; kind: 'approve' | 'reject' } | null>(null);
    const [claimingId, setClaimingId] = useState<string | null>(null);
    const [checkingId, setCheckingId] = useState<string | null>(null);

    function check(id: string) {
        setCheckingId(id);
        router.post(`/admin/deposits/${id}/check`, {}, { preserveScroll: true, onFinish: () => setCheckingId(null) });
    }

    function claim(id: string) {
        setClaimingId(id);
        router.post(`/admin/deposits/${id}/claim`, {}, { preserveScroll: true, onFinish: () => setClaimingId(null) });
    }

    function changeFilter(value: string) {
        router.get('/admin/deposits', value === 'open' ? {} : { status: value }, { preserveScroll: true });
    }

    return (
        <>
            <Head title="Deposits" />
            <div className="space-y-6">
                <div>
                    <h1 className="text-h1 text-neutral-900">Deposits</h1>
                    <p className="text-body mt-1 text-neutral-600">
                        Claim a deposit before checking it, so nobody else credits it too. Approve only after you find the transaction in the merchant
                        wallet.
                    </p>
                    <p className="text-body-sm mt-1 text-neutral-600">
                        Online payments add themselves once the provider (eSewa, Khalti, NOWPayments or the card provider) confirms them. They only
                        come here when the provider's answer is unclear.
                    </p>
                    {owedOnCardReturns && owedOnCardReturns.atomic !== '0' && (
                        <p className="text-body-sm mt-1 font-medium text-danger-text" role="status">
                            {owedOnCardReturns.formatted} {owedOnCardReturns.currency} is still owed by advertisers on card refunds and chargebacks.
                        </p>
                    )}
                </div>

                <div className="flex flex-wrap gap-2" role="group" aria-label="Filter by status">
                    {filters.map((value) => (
                        <Button key={value} size="sm" variant={value === filter ? 'primary' : 'secondary'} onClick={() => changeFilter(value)}>
                            {filterLabels[value] ?? value}
                        </Button>
                    ))}
                </div>

                {errors?.deposit && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {errors.deposit}
                    </p>
                )}

                {deposits.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">Nothing here.</p>
                ) : (
                    <ul className="space-y-3">
                        {deposits.map((item) => {
                            const isOpen = item.status === 'pending' || item.status === 'processing';
                            const claimable =
                                canProcess &&
                                !item.isViewersOwn &&
                                (item.status === 'pending' || (item.status === 'processing' && item.claimExpired && !item.claimedByViewer));
                            const canApprove = canProcess && item.status === 'processing' && item.claimedByViewer;
                            const canReject =
                                canProcess &&
                                !item.isViewersOwn &&
                                isOpen &&
                                (item.status === 'pending' || item.claimedByViewer || item.claimExpired);

                            return (
                                <li key={item.id} className="rounded-lg border border-neutral-200 bg-white p-4">
                                    <div className="flex flex-wrap items-start justify-between gap-3">
                                        <div className="space-y-1">
                                            <p className="text-body font-medium break-all text-neutral-900">
                                                {item.amount} {item.currency} &middot; {item.methodLabel} &middot;{' '}
                                                {item.online ? `paid online, order ${item.reference}` : `transaction ${item.reference}`}
                                            </p>
                                            {item.networkLabel && <p className="text-body-sm text-neutral-600">Network: {item.networkLabel}</p>}
                                            <p className="text-body-sm text-neutral-600">
                                                {item.user.name} ({item.user.email}) &middot; sent {formatDate(item.requestedAt)}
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
                                            {item.proofUrl && (
                                                <p className="text-body-sm">
                                                    <a
                                                        href={item.proofUrl}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        className="focus-ring rounded-sm text-brand-700 underline"
                                                    >
                                                        View payment screenshot
                                                    </a>
                                                </p>
                                            )}
                                            {item.earlierRejections > 0 && (
                                                <p className="text-body-sm font-medium text-danger-text" role="status">
                                                    This transaction ID was rejected{' '}
                                                    {item.earlierRejections === 1 ? 'once' : `${item.earlierRejections} times`} before.
                                                </p>
                                            )}
                                            {item.credited && (
                                                <p className="text-caption text-neutral-500">
                                                    Added {item.credited.formatted} {item.credited.currency} for {item.receivedAmount} {item.currency}{' '}
                                                    at {item.exchangeRate}
                                                    {item.rateSource === 'configured' ? ' (default rate)' : ''}
                                                    {item.rateSource === 'quoted' ? ' (rate quoted before paying)' : ''}
                                                    {item.rateSource === 'pegged' ? ' (1 USD per coin)' : ''}
                                                </p>
                                            )}
                                            {item.online && (item.gatewayStatus || item.gatewayTransactionId) && (
                                                <p className="text-caption text-neutral-500">
                                                    {item.methodLabel} says: {item.gatewayStatus ?? 'not asked yet'}
                                                    {item.gatewayTransactionId && <> &middot; transaction {item.gatewayTransactionId}</>}
                                                    {item.gatewayCheckedAt && <> &middot; checked {formatDate(item.gatewayCheckedAt)}</>}
                                                </p>
                                            )}
                                            {item.reviewReason && (
                                                <p className="text-body-sm font-medium text-danger-text" role="status">
                                                    {item.reviewReason}
                                                </p>
                                            )}
                                            {item.rejectionReason && <p className="text-body-sm text-danger-text">Reason: {item.rejectionReason}</p>}
                                            {item.returns?.map((ret) => (
                                                <div key={ret.id} className="text-body-sm flex flex-wrap items-center gap-2 text-danger-text">
                                                    <span>
                                                        {ret.kindLabel} of {ret.amount.formatted} {ret.amount.currency}:{' '}
                                                        {ret.statusLabel.toLowerCase()}
                                                        {ret.status === 'outstanding' && (
                                                            <>
                                                                {' '}
                                                                &middot; {ret.collected.formatted} taken, {ret.owed.formatted} {ret.owed.currency}{' '}
                                                                still owed
                                                            </>
                                                        )}
                                                    </span>
                                                    {canProcess && ret.status === 'outstanding' && (
                                                        <Button
                                                            size="sm"
                                                            variant="secondary"
                                                            isLoading={returnBusyId === ret.id}
                                                            onClick={() => collectReturn(ret.id)}
                                                        >
                                                            Collect now
                                                        </Button>
                                                    )}
                                                </div>
                                            ))}
                                            {item.isViewersOwn && isOpen && (
                                                <p className="text-caption text-neutral-500">This is your own deposit.</p>
                                            )}
                                        </div>
                                        <div className="flex flex-wrap gap-2">
                                            {canProcess && item.canCheck && (
                                                <Button
                                                    size="sm"
                                                    variant="secondary"
                                                    isLoading={checkingId === item.id}
                                                    onClick={() => check(item.id)}
                                                >
                                                    Check with {item.methodLabel}
                                                </Button>
                                            )}
                                            {canProcess && item.canCheckReturns && (
                                                <Button
                                                    size="sm"
                                                    variant="secondary"
                                                    isLoading={returnBusyId === item.id}
                                                    onClick={() => checkReturns(item.id)}
                                                >
                                                    Check refunds and chargebacks
                                                </Button>
                                            )}
                                            {claimable && (
                                                <Button size="sm" isLoading={claimingId === item.id} onClick={() => claim(item.id)}>
                                                    Claim
                                                </Button>
                                            )}
                                            {canApprove && (
                                                <Button size="sm" variant="success" onClick={() => setOpenForm({ id: item.id, kind: 'approve' })}>
                                                    Approve
                                                </Button>
                                            )}
                                            {canReject && (
                                                <Button size="sm" variant="danger-ghost" onClick={() => setOpenForm({ id: item.id, kind: 'reject' })}>
                                                    Reject
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                    {openForm?.id === item.id && openForm.kind === 'approve' && (
                                        <ApproveForm item={item} defaultRate={defaultRate} onDone={() => setOpenForm(null)} />
                                    )}
                                    {openForm?.id === item.id && openForm.kind === 'reject' && (
                                        <RejectForm item={item} onDone={() => setOpenForm(null)} />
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

DepositQueue.layout = (page: ReactElement) => <AdminLayout pageTitle="Deposits">{page as ReactNode}</AdminLayout>;
