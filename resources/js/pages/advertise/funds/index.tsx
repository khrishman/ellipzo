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
    mode: 'automatic' | 'manual';
    currency: string;
    account: string | null;
    accountName: string;
    referenceLabel: string;
}

interface DepositItem {
    id: string;
    methodLabel: string;
    amount: string;
    currency: string;
    reference: string;
    status: 'pending' | 'processing' | 'approved' | 'rejected' | 'cancelled';
    statusLabel: string;
    requestedAt: string | null;
    approvedAt: string | null;
    receivedAmount: string | null;
    exchangeRate: string | null;
    credited: MoneyAmount | null;
    rejectionReason: string | null;
    canCancel: boolean;
}

interface FundsProps {
    balances: {
        available: MoneyAmount;
        reserved: MoneyAmount;
    };
    methods: DepositMethod[];
    limits: {
        minimum: string;
        maximumPerRequest: string;
        maxOpenPerUser: number;
    };
    maxProofKilobytes: number;
    canRequest: boolean;
    blockedReason: string | null;
    deposits: DepositItem[];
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

export default function Funds({ balances, methods, limits, maxProofKilobytes, canRequest, blockedReason, deposits }: FundsProps) {
    const [cancellingId, setCancellingId] = useState<string | null>(null);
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
    const generalError = (errors as Record<string, string | undefined>).deposit;
    const currency = selectedMethod?.currency ?? 'NPR';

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
                        Add money to your advertising balance. Send it to our wallet, then tell us the transaction ID and our team adds it.
                    </p>
                </div>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2" role="group" aria-label="Advertising balances">
                    <BalanceCard label="Available" amount={balances.available} hint="Ready to fund new campaigns." />
                    <BalanceCard label="Reserved" amount={balances.reserved} hint="Set aside for your running campaigns." />
                </div>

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
                    <form onSubmit={handleSubmit} className="max-w-lg space-y-4 rounded-lg border border-neutral-200 bg-white p-6">
                        <h2 className="text-h4 text-neutral-900">Add funds</h2>

                        <div>
                            <label htmlFor="method" className="text-label block text-neutral-700">
                                Pay with
                            </label>
                            <select
                                id="method"
                                value={data.method}
                                onChange={(e) => setData('method', e.target.value)}
                                aria-invalid={errors.method ? 'true' : undefined}
                                className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                            >
                                {methods.map((method) => (
                                    <option key={method.key} value={method.key}>
                                        {method.label}
                                    </option>
                                ))}
                            </select>
                            {errors.method && <p className="text-body-sm mt-1.5 text-danger-text">{errors.method}</p>}
                        </div>

                        {selectedMethod?.account && (
                            <div className="text-body-sm rounded-md bg-neutral-50 p-3 text-neutral-700" aria-label="Where to send the money">
                                <p>
                                    Send the money to {selectedMethod.label} account <span className="font-semibold">{selectedMethod.account}</span> (
                                    {selectedMethod.accountName}), then fill in this form.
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
                                Between {trimAmount(limits.minimum)} and {trimAmount(limits.maximumPerRequest)} {currency} per deposit.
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
                                        <p className="text-caption text-neutral-500">Transaction ID: {item.reference}</p>
                                        {item.credited && (
                                            <p className="text-body-sm text-success-700">
                                                Added {item.credited.formatted} {item.credited.currency}
                                                {item.receivedAmount && item.exchangeRate && (
                                                    <>
                                                        {' '}
                                                        for {item.receivedAmount} {item.currency} at {item.exchangeRate} {item.currency} per USD
                                                    </>
                                                )}
                                            </p>
                                        )}
                                        {item.rejectionReason && <p className="text-body-sm text-danger-text">Reason: {item.rejectionReason}</p>}
                                    </div>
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
