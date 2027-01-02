import { Head, Link, router } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { PaginationLinks, StatCard } from '@/components/domain/admin-widgets';
import { StatusPill } from '@/components/domain/status-pill';
import AdminLayout from '@/layouts/admin-layout';
import { inputClass } from '@/lib/admin';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { Option, Pagination } from '@/types/admin';

import { driverLabel, flagTone, type RiskChecks, type RiskFlagRow } from '@/types/risk';

export interface AdminRiskIndexProps {
    flags: RiskFlagRow[];
    pagination: Pagination;
    totals: { open: number; holding: number; accounts: number };
    filters: { status: string; kind: string };
    statusFilters: string[];
    kindOptions: Option[];
    checks: RiskChecks;
}

const statusLabels: Record<string, string> = { open: 'Needs review', cleared: 'Cleared', confirmed: 'Confirmed', all: 'All' };

export default function AdminRiskIndex({ flags, pagination, totals, filters, statusFilters, kindOptions, checks }: AdminRiskIndexProps) {
    function go(status: string, kind: string) {
        const params: Record<string, string> = {};
        if (status !== 'open') params.status = status;
        if (kind) params.kind = kind;
        router.get('/admin/risk', params, { preserveScroll: true, preserveState: true });
    }

    return (
        <>
            <Head title="Risk" />
            <div className="space-y-8">
                <div>
                    <h1 className="text-h1 text-neutral-900">Risk</h1>
                    <p className="text-body mt-1 text-neutral-600">
                        Accounts that may be duplicates or misusing Ellipzo. A flag never bans anyone: check the account, then clear the flag or
                        confirm it and act from the user or payout pages.
                    </p>
                </div>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <StatCard label="Flags to review" value={totals.open} />
                    <StatCard label="Accounts flagged" value={totals.accounts} />
                    <StatCard label="Pausing withdrawals" value={totals.holding} />
                </div>

                <p className="text-body-sm text-neutral-500">
                    Recording IP and device: {checks.recording ? 'on' : 'off'}. VPN/proxy check: {driverLabel(checks.proxy)}. IP country check:{' '}
                    {driverLabel(checks.geoip)}. Flags that pause withdrawals: {checks.holdsFor.length > 0 ? checks.holdsFor.join(', ') : 'none'}.
                    Device records are deleted after {checks.retentionDays} days.
                </p>

                <section className="space-y-3">
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        <nav className="flex flex-wrap gap-2" aria-label="Filter flags by status">
                            {statusFilters.map((value) => (
                                <button
                                    key={value}
                                    type="button"
                                    onClick={() => go(value, filters.kind)}
                                    aria-current={value === filters.status ? 'page' : undefined}
                                    className={cn(
                                        'focus-ring text-body-sm rounded-full border px-3 py-1',
                                        value === filters.status
                                            ? 'border-brand-600 bg-brand-50 text-brand-700'
                                            : 'border-neutral-300 text-neutral-700',
                                    )}
                                >
                                    {statusLabels[value] ?? value}
                                </button>
                            ))}
                        </nav>
                        <div>
                            <label htmlFor="risk-kind" className="text-label block text-neutral-700">
                                Kind
                            </label>
                            <select id="risk-kind" value={filters.kind} onChange={(e) => go(filters.status, e.target.value)} className={inputClass}>
                                <option value="">All kinds</option>
                                {kindOptions.map((option) => (
                                    <option key={option.value} value={option.value}>
                                        {option.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    {flags.length === 0 ? (
                        <p className="text-body-sm text-neutral-500">No flags here.</p>
                    ) : (
                        <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b border-neutral-200 bg-neutral-50">
                                    <tr>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Account</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Flag</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Status</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Last seen</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {flags.map((flag) => (
                                        <tr key={flag.id} className="border-b border-neutral-100 align-top last:border-0">
                                            <td className="px-4 py-2">
                                                <Link
                                                    href={`/admin/risk/users/${flag.userId}`}
                                                    className="focus-ring font-medium text-brand-700 hover:underline"
                                                >
                                                    {flag.user?.name ?? `User ${flag.userId}`}
                                                </Link>
                                                {flag.user && <span className="text-caption block text-neutral-500">{flag.user.email}</span>}
                                            </td>
                                            <td className="px-4 py-2">
                                                <span className="font-medium text-neutral-900">{flag.kindLabel}</span>
                                                {flag.holdsWithdrawals && flag.status === 'open' && (
                                                    <span className="text-caption ml-2 rounded-full bg-warning-bg px-2 py-0.5 text-warning-text">
                                                        Pauses withdrawals
                                                    </span>
                                                )}
                                                <span className="text-body-sm block text-neutral-600">{flag.summary}</span>
                                            </td>
                                            <td className="px-4 py-2">
                                                <StatusPill status={flagTone[flag.status] ?? flag.status} label={flag.statusLabel} />
                                            </td>
                                            <td className="px-4 py-2 text-neutral-600">{formatDate(flag.lastSeenAt)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    <PaginationLinks pagination={pagination} label="Flags" />
                </section>
            </div>
        </>
    );
}

AdminRiskIndex.layout = (page: ReactElement) => <AdminLayout pageTitle="Risk">{page as ReactNode}</AdminLayout>;
