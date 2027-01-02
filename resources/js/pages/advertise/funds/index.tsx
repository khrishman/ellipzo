import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';

interface MoneyAmount {
    atomic: string;
    formatted: string;
    currency: string;
}

interface DepositMethod {
    key: string;
    label: string;
    manual: boolean;
    online: boolean;
    currency: string;
    account: string | null;
    accountName: string;
    referenceLabel: string;
    network: string | null;
    networkLabel: string | null;
    usdPegged: boolean;
    card?: boolean;
    limits?: Limits;
}

interface Limits {
    minimum: string;
    maximumPerRequest: string;
    maxOpenPerUser: number;
}

interface DepositItem {
    id: string;
    methodLabel: string;
    amount: string;
    currency: string;
    reference: string;
    status: 'pending' | 'processing' | 'awaiting_payment' | 'approved' | 'failed' | 'rejected' | 'cancelled';
    statusLabel: string;
    online: boolean;
    quotedRate: string | null;
    paymentExpiresAt: string | null;
    canCheck: boolean;
    payUrl: string | null;
    payTo?: { address: string; amount: string; currency: string } | null;
    networkLabel?: string | null;
    requestedAt: string | null;
    approvedAt: string | null;
    receivedAmount: string | null;
    exchangeRate: string | null;
    credited: MoneyAmount | null;
    rejectionReason: string | null;
    canCancel: boolean;
    usdPegged?: boolean;
    returns?: DepositReturnItem[];
}

interface DepositReturnItem {
    id: string;
    kind: 'refund' | 'chargeback';
    kindLabel: string;
    amount: MoneyAmount;
    owed: MoneyAmount;
    status: 'collected' | 'outstanding' | 'restored';
    statusLabel: string;
}

interface FundsProps {
    balances: {
        available: MoneyAmount;
        reserved: MoneyAmount;
    };
    methods: DepositMethod[];
    limits: Limits;
    maxProofKilobytes: number;
    canRequest: boolean;
    blockedReason: string | null;
    deposits: DepositItem[];
    quotedRate: string | null;
    returnStatus: string | null;
}

const returnMessages: Record<string, { text: string; tone: 'success' | 'neutral' | 'danger' }> = {
    'deposit-paid': { text: 'Payment confirmed. The money is in your advertising balance.', tone: 'success' },
    'deposit-waiting': {
        text: "We're waiting for the payment to be confirmed. We check again every few minutes and add it as soon as it is.",
        tone: 'neutral',
    },
    'deposit-in-review': { text: 'Our team is checking this payment and will add it once it is confirmed.', tone: 'neutral' },
    'deposit-failed': { text: 'The payment was not completed, so nothing was added. You can try again.', tone: 'danger' },
    'deposit-payment-closed': { text: 'That payment page has closed. Start a new payment if you still want to add funds.', tone: 'neutral' },
    'deposit-send-crypto': {
        text: 'Send the exact amount shown under Your deposits to the address there. We add it as soon as the payment is confirmed.',
        tone: 'neutral',
    },
};

const toneClasses = {
    success: 'border-success-200 bg-success-50 text-success-700',
    neutral: 'border-neutral-200 bg-neutral-50 text-neutral-700',
    danger: 'border-danger-text text-danger-text',
};

/** USD an amount in NPR buys at a rate in NPR per USD, rounded down to the cent. */
function estimateUsd(amount: string, rate: string | null): string | null {
    if (!rate || !/^\d+$/.test(amount.trim())) {
        return null;
    }

    const usd = Math.floor((Number(amount.trim()) / Number(rate)) * 100) / 100;

    return Number.isFinite(usd) && usd > 0 ? usd.toFixed(2) : null;
}

const dateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

function formatDate(iso: string | null): string {
    return iso ? dateFormatter.format(new Date(iso)) : '';
}

function trimAmount(value: string): string {
    return value.replace(/\.00$/, '');
}

function BalanceCard({ label, amount, hint }: { label: string; amount: MoneyAmount; hint: string }) {
    return (
        <div className="rounded-lg border border-neutral-200 bg-white p-4">
            <p className="text-caption text-neutral-500">{label}</p>
            <p className="text-h4 mt-1 text-neutral-900">
                {amount.formatted} <span className="text-body-sm font-normal text-neutral-500">{amount.currency}</span>
            </p>
            <p className="text-caption mt-1 text-neutral-500">{hint}</p>
        </div>
    );
}

export default function Funds({
    balances,
    methods,
    limits,
    maxProofKilobytes,
    canRequest,
    blockedReason,
    deposits,
    quotedRate,
    returnStatus,
}: FundsProps) {
    const [cancellingId, setCancellingId] = useState<string | null>(null);
    const [checkingId, setCheckingId] = useState<string | null>(null);
    const online = useForm<{ method: string; amount: string }>({ method: methods[0]?.key ?? '', amount: '' });
    const [notice, setNotice] = useState<string | null>(null);
    const [fileInputKey, setFileInputKey] = useState(0);
    const { data, setData, post, processing, errors, reset } = useForm<{
        method: string;
        amount: string;
        reference: string;
        proof: File | null;
    }>({
        method: methods[0]?.key ?? '',
        amount: '',
        reference: '',
        proof: null,
    });

    const selectedMethod = methods.find((method) => method.key === data.method);
    const generalError = (errors as Record<string, string | undefined>).deposit ?? (online.errors as Record<string, string | undefined>).deposit;
    const currency = selectedMethod?.currency ?? 'NPR';
    const pegged = selectedMethod?.usdPegged ?? false;
    const card = selectedMethod?.card ?? false;
    const methodLimits = selectedMethod?.limits ?? limits;
    const returnMessage = returnStatus ? returnMessages[returnStatus] : undefined;
    const estimate = pegged ? null : estimateUsd(online.data.amount, quotedRate);

    function selectMethod(key: string) {
        setData('method', key);
        online.setData('method', key);
    }

    function handleOnline(event: FormEvent) {
        event.preventDefault();
        setNotice(null);
        // The server answers with the gateway's page, and Inertia leaves
        // the app to open it.
        online.post('/advertise/funds/online', { preserveScroll: true });
    }

    function handleCheck(id: string) {
        setCheckingId(id);
        setNotice(null);
        router.post(`/advertise/funds/deposits/${id}/check`, {}, { preserveScroll: true, onFinish: () => setCheckingId(null) });
    }

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        setNotice(null);
        post('/advertise/funds/deposits', {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                reset('amount', 'reference', 'proof');
                setFileInputKey((key) => key + 1);
                setNotice('Deposit sent for review. We add it to your balance once we find the payment.');
            },
        });
    }

    function handleCancel(id: string) {
        setCancellingId(id);
        setNotice(null);
        router.post(
            `/advertise/funds/deposits/${id}/cancel`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => setNotice('Deposit request cancelled.'),
                onFinish: () => setCancellingId(null),
            },
        );
    }

    return (
        <>
            <Head title="Funds" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Funds</h1>
                    <p className="text-body text-neutral-600">
                        Add money to your advertising balance. Pay online and it is added as soon as the payment is confirmed, or send it to our
                        wallet yourself and our team adds it.
                    </p>
                </div>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2" role="group" aria-label="Advertising balances">
                    <BalanceCard label="Available" amount={balances.available} hint="Ready to fund new campaigns." />
                    <BalanceCard label="Reserved" amount={balances.reserved} hint="Set aside for your running campaigns." />
                </div>

                <p className="text-body-sm text-neutral-600">
                    Want unused money back?{' '}
                    <a href="/support/new?category=deposit" className="focus-ring rounded-sm text-brand-700 underline">
                        Ask for a refund
                    </a>{' '}
                    from your available balance. Our team handles each refund by hand.
                </p>

                {returnMessage && !notice && (
                    <p className={`text-body-sm rounded-md border px-4 py-3 ${toneClasses[returnMessage.tone]}`} role="status">
                        {returnMessage.text}
                    </p>
                )}

                {notice && (
                    <p className="text-body-sm rounded-md border border-success-200 bg-success-50 px-4 py-3 text-success-700" role="status">
                        {notice}
                    </p>
                )}

                {generalError && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {generalError}
                    </p>
                )}

                {canRequest && methods.length > 0 ? (
                    <div className="max-w-lg space-y-4 rounded-lg border border-neutral-200 bg-white p-6">
                        <h2 className="text-h4 text-neutral-900">Add funds</h2>

                        <div>
                            <label htmlFor="method" className="text-label block text-neutral-700">
                                Pay with
                            </label>
                            <select
                                id="method"
                                value={data.method}
                                onChange={(e) => selectMethod(e.target.value)}
                                aria-invalid={errors.method || online.errors.method ? 'true' : undefined}
                                className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                            >
                                {methods.map((method) => (
                                    <option key={method.key} value={method.key}>
                                        {method.label}
                                    </option>
                                ))}
                            </select>
                            {(errors.method || online.errors.method) && (
                                <p className="text-body-sm mt-1.5 text-danger-text">{errors.method ?? online.errors.method}</p>
                            )}
                        </div>

                        {selectedMethod?.online && (
                            <form onSubmit={handleOnline} className="space-y-4" aria-label="Pay online">
                                <div>
                                    <label htmlFor="online-amount" className="text-label block text-neutral-700">
                                        {pegged ? 'Amount to add (USD)' : `Amount to pay (${currency})`}
                                    </label>
                                    <input
                                        id="online-amount"
                                        type="text"
                                        inputMode={pegged ? 'decimal' : 'numeric'}
                                        required
                                        value={online.data.amount}
                                        onChange={(e) => online.setData('amount', e.target.value)}
                                        aria-invalid={online.errors.amount ? 'true' : undefined}
                                        aria-describedby="online-amount-hint"
                                        className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                                    />
                                    {card ? (
                                        <p id="online-amount-hint" className="text-caption mt-1.5 text-neutral-500">
                                            Between {trimAmount(methodLimits.minimum)} and {trimAmount(methodLimits.maximumPerRequest)} USD. You'll
                                            pay on our card provider's secure checkout page by card, Apple Pay or Google Pay, and the money is added
                                            as soon as the payment is confirmed. We never see your card number.
                                        </p>
                                    ) : pegged ? (
                                        <p id="online-amount-hint" className="text-caption mt-1.5 text-neutral-500">
                                            Between {trimAmount(methodLimits.minimum)} and {trimAmount(methodLimits.maximumPerRequest)} USD. We'll
                                            show you a {currency} address on {selectedMethod.networkLabel} and the exact amount to send.
                                        </p>
                                    ) : (
                                        <p id="online-amount-hint" className="text-caption mt-1.5 text-neutral-500">
                                            Whole rupees, between {trimAmount(methodLimits.minimum)} and {trimAmount(methodLimits.maximumPerRequest)}{' '}
                                            {currency}.
                                            {quotedRate && (
                                                <>
                                                    {' '}
                                                    Today's rate is {quotedRate} {currency} per USD.
                                                </>
                                            )}
                                        </p>
                                    )}
                                    {estimate && (
                                        <p className="text-body-sm mt-1.5 text-neutral-700" role="status">
                                            You'll get {estimate} USD in your advertising balance.
                                        </p>
                                    )}
                                    {online.errors.amount && <p className="text-body-sm mt-1.5 text-danger-text">{online.errors.amount}</p>}
                                </div>
                                <Button type="submit" isLoading={online.processing}>
                                    {card ? 'Pay by card' : pegged ? `Get a ${selectedMethod.label} address` : `Pay with ${selectedMethod.label}`}
                                </Button>
                            </form>
                        )}

                        {selectedMethod?.manual && (
                            <form onSubmit={handleSubmit} className="space-y-4" aria-label="Send it yourself">
                                {selectedMethod.online && (
                                    <h3 className="text-label border-t border-neutral-200 pt-4 text-neutral-900">
                                        Or send it to our wallet yourself
                                    </h3>
                                )}

                                {selectedMethod?.account && selectedMethod.network && (
                                    <div
                                        className="text-body-sm rounded-md border border-warning-border bg-warning-bg p-3 text-neutral-800"
                                        aria-label="Where to send the money"
                                    >
                                        <p className="text-body font-semibold text-neutral-900">Network: {selectedMethod.networkLabel}</p>
                                        <p className="mt-1">Send {currency} on this network only, to Ellipzo's address:</p>
                                        <p className="mt-1 font-mono text-sm font-semibold break-all text-neutral-900" data-testid="deposit-address">
                                            {selectedMethod.account}
                                        </p>
                                        <p className="text-caption mt-2 text-neutral-700">
                                            Coins sent on another network or to another address can't be recovered. Once it's sent, fill in this form
                                            with the transaction hash. We add 1 USD for each {currency} that arrives.
                                        </p>
                                    </div>
                                )}

                                {selectedMethod?.account && !selectedMethod.network && (
                                    <div className="text-body-sm rounded-md bg-neutral-50 p-3 text-neutral-700" aria-label="Where to send the money">
                                        <p>
                                            Send the money to {selectedMethod.label} account{' '}
                                            <span className="font-semibold">{selectedMethod.account}</span> ({selectedMethod.accountName}), then fill
                                            in this form.
                                        </p>
                                        <p className="text-caption mt-1 text-neutral-500">
                                            We add it to your balance in USD at the exchange rate on the day we check it.
                                        </p>
                                    </div>
                                )}

                                <div>
                                    <label htmlFor="amount" className="text-label block text-neutral-700">
                                        Amount you sent ({currency})
                                    </label>
                                    <input
                                        id="amount"
                                        type="text"
                                        inputMode="decimal"
                                        required
                                        value={data.amount}
                                        onChange={(e) => setData('amount', e.target.value)}
                                        aria-invalid={errors.amount ? 'true' : undefined}
                                        aria-describedby="amount-hint"
                                        className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                                    />
                                    <p id="amount-hint" className="text-caption mt-1.5 text-neutral-500">
                                        Between {trimAmount(methodLimits.minimum)} and {trimAmount(methodLimits.maximumPerRequest)} {currency} per
                                        deposit.
                                    </p>
                                    {errors.amount && <p className="text-body-sm mt-1.5 text-danger-text">{errors.amount}</p>}
                                </div>

                                <div>
                                    <label htmlFor="reference" className="text-label block text-neutral-700">
                                        {selectedMethod?.referenceLabel ?? 'Transaction ID'}
                                    </label>
                                    <input
                                        id="reference"
                                        type="text"
                                        autoComplete="off"
                                        spellCheck={false}
                                        required
                                        value={data.reference}
                                        onChange={(e) => setData('reference', e.target.value)}
                                        aria-invalid={errors.reference ? 'true' : undefined}
                                        className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                                    />
                                    {errors.reference && <p className="text-body-sm mt-1.5 text-danger-text">{errors.reference}</p>}
                                </div>

                                <div>
                                    <label htmlFor="proof" className="text-label block text-neutral-700">
                                        Payment screenshot (optional)
                                    </label>
                                    <input
                                        key={fileInputKey}
                                        id="proof"
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        onChange={(e) => setData('proof', e.target.files?.[0] ?? null)}
                                        aria-invalid={errors.proof ? 'true' : undefined}
                                        aria-describedby="proof-hint"
                                        className="focus-ring mt-1.5 block w-full text-sm text-neutral-700"
                                    />
                                    <p id="proof-hint" className="text-caption mt-1.5 text-neutral-500">
                                        JPG, PNG or WebP, up to {Math.round(maxProofKilobytes / 1024)} MB. It helps us find your payment faster.
                                    </p>
                                    {errors.proof && <p className="text-body-sm mt-1.5 text-danger-text">{errors.proof}</p>}
                                </div>

                                <Button type="submit" isLoading={processing}>
                                    Send for review
                                </Button>
                            </form>
                        )}
                    </div>
                ) : (
                    <p className="text-body max-w-lg rounded-lg border border-neutral-200 bg-white p-6 text-neutral-600">
                        {blockedReason ?? 'Adding funds is not available right now.'}
                    </p>
                )}

                <section className="space-y-3" aria-labelledby="history-heading">
                    <h2 id="history-heading" className="text-h4 text-neutral-900">
                        Your deposits
                    </h2>

                    {deposits.length === 0 ? (
                        <p className="text-body-sm text-neutral-500">You haven't made a deposit yet.</p>
                    ) : (
                        <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                            {deposits.map((item) => (
                                <li key={item.id} className="flex flex-wrap items-start justify-between gap-3 p-4">
                                    <div className="space-y-1">
                                        <p className="text-body font-medium text-neutral-900">
                                            {item.amount} {item.currency} by {item.methodLabel}
                                        </p>
                                        <p className="text-body-sm text-neutral-600">
                                            {item.statusLabel} &middot; sent {formatDate(item.requestedAt)}
                                            {item.approvedAt && <> &middot; added {formatDate(item.approvedAt)}</>}
                                        </p>
                                        {item.payTo && (
                                            <div
                                                className="text-body-sm rounded-md border border-warning-border bg-warning-bg p-3 text-neutral-800"
                                                data-testid="pay-to"
                                            >
                                                <p>
                                                    Send exactly{' '}
                                                    <span className="font-semibold">
                                                        {item.payTo.amount} {item.payTo.currency}
                                                    </span>
                                                    {item.networkLabel && <> on {item.networkLabel}</>} to:
                                                </p>
                                                <p className="mt-1 font-mono text-sm font-semibold break-all text-neutral-900">
                                                    {item.payTo.address}
                                                </p>
                                                {item.paymentExpiresAt && (
                                                    <p className="text-caption mt-1 text-neutral-700">
                                                        Send it before {formatDate(item.paymentExpiresAt)}.
                                                    </p>
                                                )}
                                            </div>
                                        )}
                                        {item.online ? (
                                            <p className="text-caption text-neutral-500">
                                                Paid online &middot; order {item.reference}
                                                {item.status === 'awaiting_payment' && item.quotedRate && !item.networkLabel && !item.usdPegged && (
                                                    <>
                                                        {' '}
                                                        &middot; at {item.quotedRate} {item.currency} per USD
                                                    </>
                                                )}
                                            </p>
                                        ) : (
                                            <p className="text-caption break-all text-neutral-500">
                                                {item.networkLabel ? 'Transaction hash' : 'Transaction ID'}: {item.reference}
                                            </p>
                                        )}
                                        {item.credited && (
                                            <p className="text-body-sm text-success-700">
                                                Added {item.credited.formatted} {item.credited.currency}
                                                {item.receivedAmount && item.networkLabel && (
                                                    <>
                                                        {' '}
                                                        for {item.receivedAmount} {item.currency}
                                                    </>
                                                )}
                                                {item.receivedAmount && item.exchangeRate && !item.networkLabel && !item.usdPegged && (
                                                    <>
                                                        {' '}
                                                        for {item.receivedAmount} {item.currency} at {item.exchangeRate} {item.currency} per USD
                                                    </>
                                                )}
                                            </p>
                                        )}
                                        {item.rejectionReason && <p className="text-body-sm text-danger-text">Reason: {item.rejectionReason}</p>}
                                        {item.returns?.map((ret) => (
                                            <p key={ret.id} className="text-body-sm text-danger-text">
                                                {ret.kindLabel} of {ret.amount.formatted} {ret.amount.currency}: {ret.statusLabel.toLowerCase()}
                                                {ret.status === 'outstanding' && (
                                                    <>
                                                        {' '}
                                                        ({ret.owed.formatted} {ret.owed.currency} will be taken from your advertising balance when it
                                                        has money again)
                                                    </>
                                                )}
                                            </p>
                                        ))}
                                    </div>
                                    <div className="flex flex-wrap gap-2">
                                        {item.payUrl && (
                                            <a
                                                href={item.payUrl}
                                                className="focus-ring text-body-sm rounded-md border border-neutral-300 px-3 py-1.5 text-neutral-900"
                                            >
                                                Continue payment
                                            </a>
                                        )}
                                        {item.canCheck && (
                                            <Button
                                                variant="secondary"
                                                size="sm"
                                                isLoading={checkingId === item.id}
                                                onClick={() => handleCheck(item.id)}
                                            >
                                                Check payment
                                            </Button>
                                        )}
                                        {item.canCancel && (
                                            <Button
                                                variant="secondary"
                                                size="sm"
                                                isLoading={cancellingId === item.id}
                                                onClick={() => handleCancel(item.id)}
                                            >
                                                Cancel
                                            </Button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}

Funds.layout = (page: ReactElement) => <AppLayout pageTitle="Funds">{page as ReactNode}</AppLayout>;
