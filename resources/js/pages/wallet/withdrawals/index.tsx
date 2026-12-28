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

interface PayoutMethod {
    key: string;
    label: string;
    mode: 'automatic' | 'manual';
    destinationLabel: string;
    payoutCurrency: string;
    network: string | null;
    networkLabel: string | null;
    destinationHint: string | null;
    minimum: string | null;
    fee: string;
    feeFreeFrom: string | null;
}

interface WithdrawalItem {
    id: string;
    methodLabel: string;
    destination: string;
    amount: MoneyAmount;
    fee: MoneyAmount;
    amountToSend: MoneyAmount;
    networkLabel: string | null;
    status: 'pending' | 'processing' | 'paid' | 'rejected' | 'cancelled';
    statusLabel: string;
    requestedAt: string | null;
    paidAt: string | null;
    reference: string | null;
    rejectionReason: string | null;
    canCancel: boolean;
}

interface WithdrawalsProps {
    balances: {
        available: MoneyAmount;
        locked: MoneyAmount;
        paid: MoneyAmount;
    };
    methods: PayoutMethod[];
    limits: {
        minimum: string;
        maximumPerRequest: string;
        daily: string;
        rolling30Days: string;
        currency: string;
    };
    canRequest: boolean;
    blockedReason: string | null;
    withdrawals: WithdrawalItem[];
}

const dateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

function formatDate(iso: string | null): string {
    return iso ? dateFormatter.format(new Date(iso)) : '';
}

function trimAmount(value: string): string {
    return value.replace(/\.?0+$/, '');
}

function isZero(value: string): boolean {
    return Number(value) === 0;
}

function feeHint(method: PayoutMethod, currency: string): string | null {
    if (isZero(method.fee)) {
        return null;
    }

    return method.feeFreeFrom
        ? `A fee of ${trimAmount(method.fee)} ${currency} is kept from withdrawals under ${trimAmount(method.feeFreeFrom)} ${currency}.`
        : `A fee of ${trimAmount(method.fee)} ${currency} is kept from each withdrawal.`;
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

export default function Withdrawals({ balances, methods, limits, canRequest, blockedReason, withdrawals }: WithdrawalsProps) {
    const [cancellingId, setCancellingId] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const { data, setData, post, processing, errors, reset } = useForm({
        method: methods[0]?.key ?? '',
        destination: '',
        amount: '',
    });

    const selectedMethod = methods.find((method) => method.key === data.method);
    const generalError = (errors as Record<string, string | undefined>).withdrawal;

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        setNotice(null);
        post('/withdrawals', {
            preserveScroll: true,
            onSuccess: () => {
                reset('destination', 'amount');
                setNotice('Withdrawal requested. The amount is locked until we pay it.');
            },
        });
    }

    function handleCancel(id: string) {
        setCancellingId(id);
        setNotice(null);
        router.post(
            `/withdrawals/${id}/cancel`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => setNotice('Withdrawal cancelled. The amount is back in your available balance.'),
                onFinish: () => setCancellingId(null),
            },
        );
    }

    return (
        <>
            <Head title="Withdrawals" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Withdrawals</h1>
                    <p className="text-body text-neutral-600">
                        Take your earnings out to a payout account. Requests are checked and paid by our team.
                    </p>
                </div>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3" role="group" aria-label="Withdrawal balances">
                    <BalanceCard label="Available" amount={balances.available} hint="You can withdraw this now." />
                    <BalanceCard label="Locked" amount={balances.locked} hint="In a withdrawal that is being processed." />
                    <BalanceCard label="Paid out" amount={balances.paid} hint="Total sent to you so far." />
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
                        <h2 className="text-h4 text-neutral-900">Request a withdrawal</h2>

                        <div>
                            <label htmlFor="method" className="text-label block text-neutral-700">
                                Payout method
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
                            {selectedMethod?.network ? (
                                <div className="mt-2 rounded-md border border-warning-border bg-warning-bg px-3 py-2" data-testid="network-notice">
                                    <p className="text-body font-semibold text-neutral-900">Network: {selectedMethod.networkLabel}</p>
                                    <p className="text-caption mt-1 text-neutral-700">
                                        We send {selectedMethod.payoutCurrency} on this network only. Use a wallet address on{' '}
                                        {selectedMethod.networkLabel}: coins sent to an address on another network can't be recovered.
                                    </p>
                                </div>
                            ) : (
                                selectedMethod?.mode === 'manual' && (
                                    <p className="text-caption mt-1.5 text-neutral-500">
                                        Paid by hand in {selectedMethod.payoutCurrency}, at the rate on the day we send it.
                                    </p>
                                )
                            )}
                            {errors.method && <p className="text-body-sm mt-1.5 text-danger-text">{errors.method}</p>}
                        </div>

                        <div>
                            <label htmlFor="destination" className="text-label block text-neutral-700">
                                {selectedMethod?.destinationLabel ?? 'Payout account'}
                            </label>
                            <input
                                id="destination"
                                type="text"
                                inputMode={selectedMethod?.network ? 'text' : 'numeric'}
                                autoComplete="off"
                                spellCheck={false}
                                required
                                value={data.destination}
                                onChange={(e) => setData('destination', e.target.value)}
                                aria-invalid={errors.destination ? 'true' : undefined}
                                className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                            />
                            {selectedMethod?.destinationHint && (
                                <p className="text-caption mt-1.5 text-neutral-500">{selectedMethod.destinationHint}</p>
                            )}
                            {errors.destination && <p className="text-body-sm mt-1.5 text-danger-text">{errors.destination}</p>}
                        </div>

                        <div>
                            <label htmlFor="amount" className="text-label block text-neutral-700">
                                Amount ({limits.currency})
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
                                Between {trimAmount(selectedMethod?.minimum ?? limits.minimum)} and {trimAmount(limits.maximumPerRequest)}{' '}
                                {limits.currency} per request, up to {trimAmount(limits.daily)} a day and {trimAmount(limits.rolling30Days)} in 30
                                days.
                                {selectedMethod && feeHint(selectedMethod, limits.currency) && <> {feeHint(selectedMethod, limits.currency)}</>}
                            </p>
                            {errors.amount && <p className="text-body-sm mt-1.5 text-danger-text">{errors.amount}</p>}
                        </div>

                        <Button type="submit" isLoading={processing}>
                            Request withdrawal
                        </Button>
                    </form>
                ) : (
                    <p className="text-body max-w-lg rounded-lg border border-neutral-200 bg-white p-6 text-neutral-600">
                        {blockedReason ?? 'Withdrawals are not available right now.'}
                    </p>
                )}

                <section className="space-y-3" aria-labelledby="history-heading">
                    <h2 id="history-heading" className="text-h4 text-neutral-900">
                        Your withdrawals
                    </h2>

                    {withdrawals.length === 0 ? (
                        <p className="text-body-sm text-neutral-500">You haven't requested a withdrawal yet.</p>
                    ) : (
                        <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                            {withdrawals.map((item) => (
                                <li key={item.id} className="flex flex-wrap items-start justify-between gap-3 p-4">
                                    <div className="space-y-1">
                                        <p className="text-body font-medium break-all text-neutral-900">
                                            {item.amount.formatted} {item.amount.currency} to {item.methodLabel} ({item.destination})
                                        </p>
                                        {!isZero(item.fee.formatted) && (
                                            <p className="text-caption text-neutral-500">
                                                Fee {item.fee.formatted} {item.fee.currency}, so {item.amountToSend.formatted}{' '}
                                                {item.amountToSend.currency} is sent
                                            </p>
                                        )}
                                        <p className="text-body-sm text-neutral-600">
                                            {item.statusLabel} &middot; requested {formatDate(item.requestedAt)}
                                            {item.paidAt && <> &middot; paid {formatDate(item.paidAt)}</>}
                                        </p>
                                        {item.reference && (
                                            <p className="text-caption break-all text-neutral-500">
                                                {item.networkLabel ? 'Transaction hash' : 'Reference'}: {item.reference}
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

Withdrawals.layout = (page: ReactElement) => <AppLayout pageTitle="Withdrawals">{page as ReactNode}</AppLayout>;
