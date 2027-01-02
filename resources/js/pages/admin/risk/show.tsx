import { Head, Link, useForm, usePage } from '@inertiajs/react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import AdminLayout from '@/layouts/admin-layout';
import { inputClass } from '@/lib/admin';
import { formatDate, formatMoney } from '@/lib/format';
import type { MoneyAmount } from '@/types/campaigns';
import { driverLabel, flagTone, type RiskChecks, type RiskFlagRow, type RiskPerson } from '@/types/risk';

interface SignalRow {
    id: number;
    event: string;
    eventLabel: string;
    ipAddress: string | null;
    ipCountry: string | null;
    device: string | null;
    fingerprint: string | null;
    userAgent: string | null;
    proxyReason: string | null;
    at: string;
}

export interface AdminRiskShowProps {
    user: RiskPerson & { countryCode: string | null; joinedAt: string | null; twoFactorEnabled: boolean };
    flags: RiskFlagRow[];
    linkedAccounts: (RiskPerson & { openFlags: number; via: string[] })[];
    signals: SignalRow[];
    openWithdrawal: { id: string; amount: MoneyAmount; held: boolean; heldByFlags: boolean; reviewReason: string | null } | null;
    checks: RiskChecks;
    can: { review: boolean; viewUser: boolean; viewPayouts: boolean };
}

function ReviewForm({ flag }: { flag: RiskFlagRow }) {
    const { data, setData, post, processing, errors } = useForm({ note: '' });

    function send(action: 'clear' | 'confirm') {
        post(`/admin/risk/flags/${flag.id}/${action}`, { preserveScroll: true });
    }

    return (
        <form onSubmit={(event: FormEvent) => event.preventDefault()} className="mt-3 space-y-2" noValidate>
            <label htmlFor={`note-${flag.id}`} className="text-label block text-neutral-700">
                What did you check?
            </label>
            <input
                id={`note-${flag.id}`}
                type="text"
                maxLength={255}
                value={data.note}
                onChange={(e) => setData('note', e.target.value)}
                aria-invalid={errors.note ? 'true' : undefined}
                className={inputClass}
                placeholder="For example: brothers sharing one laptop, spoke on support"
            />
            {errors.note && <p className="text-body-sm text-danger-text">{errors.note}</p>}
            <div className="flex flex-wrap gap-2">
                <Button type="button" size="sm" disabled={processing} onClick={() => send('clear')}>
                    Clear flag
                </Button>
                <Button type="button" size="sm" variant="secondary" disabled={processing} onClick={() => send('confirm')}>
                    Confirm flag
                </Button>
            </div>
        </form>
    );
}

export default function AdminRiskShow({ user, flags, linkedAccounts, signals, openWithdrawal, checks, can }: AdminRiskShowProps) {
    const { props } = usePage<{ errors?: Record<string, string> }>();
    const flagError = props.errors?.flag;
    const openFlags = flags.filter((flag) => flag.status === 'open');
    const pastFlags = flags.filter((flag) => flag.status !== 'open');

    return (
        <>
            <Head title={`Risk: ${user.name}`} />
            <div className="space-y-8">
                <div className="space-y-2">
                    <Link href="/admin/risk" className="focus-ring text-body-sm text-brand-700 hover:underline">
                        ← All flags
                    </Link>
                    <h1 className="text-h1 text-neutral-900">{user.name}</h1>
                    <p className="text-body-sm text-neutral-600">
                        {user.email} · User {user.id} · Country {user.countryCode ?? 'not set'} · Joined {formatDate(user.joinedAt)} · Two-step login{' '}
                        {user.twoFactorEnabled ? 'on' : 'off'}
                    </p>
                    {can.viewUser && (
                        <Link href={`/admin/users/${user.id}`} className="focus-ring text-body-sm text-brand-700 hover:underline">
                            Open the user page to change the account status →
                        </Link>
                    )}
                </div>

                {flagError && (
                    <p role="alert" className="text-body-sm rounded-md border border-danger-border bg-danger-bg p-3 text-danger-text">
                        {flagError}
                    </p>
                )}

                {openWithdrawal && (
                    <section className="rounded-lg border border-neutral-200 bg-white p-4">
                        <h2 className="text-h4 text-neutral-900">Open withdrawal: {formatMoney(openWithdrawal.amount)}</h2>
                        <p className="text-body-sm mt-1 text-neutral-600">
                            {openWithdrawal.heldByFlags
                                ? 'Paused by the flags below. Clearing the last flag that pauses withdrawals lets it be paid.'
                                : openWithdrawal.held
                                  ? `Held in the payout queue: ${openWithdrawal.reviewReason ?? ''}`
                                  : 'Not held.'}
                        </p>
                        {can.viewPayouts && (
                            <Link href="/admin/payouts" className="focus-ring text-body-sm text-brand-700 hover:underline">
                                Open the payout queue →
                            </Link>
                        )}
                    </section>
                )}

                <section className="space-y-3">
                    <h2 className="text-h3 text-neutral-900">Needs review</h2>
                    {openFlags.length === 0 ? (
                        <p className="text-body-sm text-neutral-500">Nothing to review on this account.</p>
                    ) : (
                        <ul className="space-y-3">
                            {openFlags.map((flag) => (
                                <li key={flag.id} className="rounded-lg border border-neutral-200 bg-white p-4">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-medium text-neutral-900">{flag.kindLabel}</span>
                                        {flag.holdsWithdrawals && (
                                            <span className="text-caption rounded-full bg-warning-bg px-2 py-0.5 text-warning-text">
                                                Pauses withdrawals
                                            </span>
                                        )}
                                    </div>
                                    <p className="text-body-sm mt-1 text-neutral-700">{flag.summary}</p>
                                    <p className="text-caption mt-1 text-neutral-500">
                                        First seen {formatDate(flag.detectedAt)}, last seen {formatDate(flag.lastSeenAt)}
                                    </p>
                                    {can.review ? (
                                        <ReviewForm flag={flag} />
                                    ) : (
                                        <p className="text-body-sm mt-2 text-neutral-500">You can't review flags on this account.</p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <section className="space-y-3">
                    <h2 className="text-h3 text-neutral-900">Linked accounts</h2>
                    {linkedAccounts.length === 0 ? (
                        <p className="text-body-sm text-neutral-500">No other accounts linked.</p>
                    ) : (
                        <ul className="divide-y divide-neutral-100 rounded-lg border border-neutral-200 bg-white">
                            {linkedAccounts.map((account) => (
                                <li key={account.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
                                    <span>
                                        <Link
                                            href={`/admin/risk/users/${account.id}`}
                                            className="focus-ring font-medium text-brand-700 hover:underline"
                                        >
                                            {account.name}
                                        </Link>
                                        <span className="text-caption block text-neutral-500">
                                            {account.email} · {account.via.join(', ')}
                                        </span>
                                    </span>
                                    <span className="text-body-sm text-neutral-600">
                                        {account.openFlags > 0
                                            ? `${account.openFlags} open flag${account.openFlags === 1 ? '' : 's'}`
                                            : 'No open flags'}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                {pastFlags.length > 0 && (
                    <section className="space-y-3">
                        <h2 className="text-h3 text-neutral-900">Reviewed</h2>
                        <ul className="space-y-2">
                            {pastFlags.map((flag) => (
                                <li key={flag.id} className="text-body-sm rounded-lg border border-neutral-200 bg-white p-3 text-neutral-700">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-medium text-neutral-900">{flag.kindLabel}</span>
                                        <StatusPill status={flagTone[flag.status] ?? flag.status} label={flag.statusLabel} />
                                    </div>
                                    <p className="mt-1">{flag.summary}</p>
                                    <p className="text-caption mt-1 text-neutral-500">
                                        {flag.reviewedBy ?? 'Staff'} on {formatDate(flag.reviewedAt)}: {flag.reviewNote}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <section className="space-y-3">
                    <h2 className="text-h3 text-neutral-900">Where this account was used</h2>
                    <p className="text-body-sm text-neutral-500">
                        Latest {signals.length} records. Device and browser columns show the start of a scrambled id, so matching values mean the same
                        browser. IP country check: {driverLabel(checks.geoip)}.
                    </p>
                    {signals.length === 0 ? (
                        <p className="text-body-sm text-neutral-500">Nothing recorded yet.</p>
                    ) : (
                        <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b border-neutral-200 bg-neutral-50">
                                    <tr>
                                        <th className="px-4 py-2 font-medium text-neutral-500">When</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">What</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">IP address</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Device</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Browser</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {signals.map((signal) => (
                                        <tr key={signal.id} className="border-b border-neutral-100 align-top last:border-0">
                                            <td className="px-4 py-2 whitespace-nowrap text-neutral-600">{formatDate(signal.at)}</td>
                                            <td className="px-4 py-2 text-neutral-900">{signal.eventLabel}</td>
                                            <td className="px-4 py-2 text-neutral-900">
                                                {signal.ipAddress ?? 'Unknown'}
                                                {signal.ipCountry && <span className="text-neutral-500"> ({signal.ipCountry})</span>}
                                                {signal.proxyReason && (
                                                    <span className="text-caption block text-warning-text">{signal.proxyReason}</span>
                                                )}
                                            </td>
                                            <td className="px-4 py-2 font-mono text-xs text-neutral-700">
                                                {signal.device ?? '-'}
                                                {signal.fingerprint && <span className="block text-neutral-500">fp {signal.fingerprint}</span>}
                                            </td>
                                            <td className="max-w-xs px-4 py-2 text-xs break-words text-neutral-600">
                                                {signal.userAgent ?? 'Unknown'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>
        </>
    );
}

AdminRiskShow.layout = (page: ReactElement) => <AdminLayout pageTitle="Risk">{page as ReactNode}</AdminLayout>;
