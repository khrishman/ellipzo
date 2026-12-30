import { Head, Link, router } from '@inertiajs/react';
import { type FormEvent, type ReactElement, type ReactNode, useState } from 'react';

import { PaginationLinks, StatCard } from '@/components/domain/admin-widgets';
import { inputClass } from '@/lib/admin';
import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import AdminLayout from '@/layouts/admin-layout';
import { cn } from '@/lib/utils';
import { formatDate, formatMoney } from '@/lib/format';
import type { Pagination } from '@/types/admin';
import type { MoneyAmount } from '@/types/campaigns';

interface Person {
    id: number;
    name: string;
    email: string;
}

interface ReferralRow {
    id: string;
    referrer: Person | null;
    referred: Person | null;
    commissionPercent: string;
    commissionEndsAt: string | null;
    earned: MoneyAmount;
    status: 'earning' | 'ended' | 'disqualified';
    statusLabel: string;
    joinedAt: string | null;
}

export interface AdminReferralsProps {
    totals: { all: number; earning: number; ended: number; disqualified: number; commissionPaid: MoneyAmount };
    topReferrers: { id: number; name: string | null; email: string | null; referredCount: number; earned: MoneyAmount }[];
    referrals: ReferralRow[];
    pagination: Pagination;
    filters: { status: string; q: string };
    statusFilters: string[];
    program: { enabled: boolean; commissionPercent: string; commissionDays: number; dailySignupLimit: number };
}

const filterLabels: Record<string, string> = { all: 'All', earning: 'Earning', ended: 'Ended', disqualified: 'Disqualified' };

function PersonLink({ person }: { person: Person | null }) {
    if (!person) {
        return <span className="text-neutral-400">Deleted user</span>;
    }
    return (
        <>
            <Link href={`/admin/users/${person.id}`} className="focus-ring font-medium text-brand-700 hover:underline">
                {person.name}
            </Link>
            <span className="text-caption block text-neutral-500">{person.email}</span>
        </>
    );
}

export default function AdminReferrals({ totals, topReferrers, referrals, pagination, filters, statusFilters, program }: AdminReferralsProps) {
    const [q, setQ] = useState(filters.q);

    function go(status: string, search: string) {
        const params: Record<string, string> = {};
        if (status !== 'all') params.status = status;
        if (search.trim()) params.q = search.trim();
        router.get('/admin/referrals', params, { preserveScroll: true, preserveState: true });
    }

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        go(filters.status, q);
    }

    return (
        <>
            <Head title="Referrals" />
            <div className="space-y-8">
                <div>
                    <h1 className="text-h1 text-neutral-900">Referrals</h1>
                    <p className="text-body mt-1 text-neutral-600">
                        {program.enabled
                            ? `The program is on: referrers get ${program.commissionPercent}% of a friend's task rewards for ${program.commissionDays} days.`
                            : 'The referral program is switched off. Existing referrals are still listed.'}
                    </p>
                </div>

                <div className="grid grid-cols-2 gap-4 lg:grid-cols-5">
                    <StatCard label="Referrals" value={totals.all} />
                    <StatCard label="Earning now" value={totals.earning} />
                    <StatCard label="Ended" value={totals.ended} />
                    <StatCard label="Disqualified" value={totals.disqualified} />
                    <StatCard label="Paid to referrers" value={formatMoney(totals.commissionPaid)} />
                </div>

                <section className="space-y-3">
                    <h2 className="text-h3 text-neutral-900">Top referrers</h2>
                    {topReferrers.length === 0 ? (
                        <p className="text-body-sm text-neutral-500">No referrals yet.</p>
                    ) : (
                        <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b border-neutral-200 bg-neutral-50">
                                    <tr>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Referrer</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">People invited</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Earned</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {topReferrers.map((row) => (
                                        <tr key={row.id} className="border-b border-neutral-100 last:border-0">
                                            <td className="px-4 py-2">
                                                <PersonLink person={row.name ? { id: row.id, name: row.name, email: row.email ?? '' } : null} />
                                            </td>
                                            <td className="px-4 py-2 text-neutral-900">{row.referredCount}</td>
                                            <td className="px-4 py-2 text-neutral-900 tabular-nums">{formatMoney(row.earned)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <section className="space-y-3">
                    <h2 className="text-h3 text-neutral-900">All referrals</h2>
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        <nav className="flex flex-wrap gap-2" aria-label="Filter referrals">
                            {statusFilters.map((value) => (
                                <button
                                    key={value}
                                    type="button"
                                    onClick={() => go(value, q)}
                                    aria-current={value === filters.status ? 'page' : undefined}
                                    className={cn(
                                        'focus-ring text-body-sm rounded-full border px-3 py-1',
                                        value === filters.status
                                            ? 'border-brand-600 bg-brand-50 text-brand-700'
                                            : 'border-neutral-300 text-neutral-700',
                                    )}
                                >
                                    {filterLabels[value] ?? value}
                                </button>
                            ))}
                        </nav>
                        <form onSubmit={handleSubmit} className="flex items-end gap-2">
                            <div>
                                <label htmlFor="referral-search" className="text-label block text-neutral-700">
                                    Search by name or email
                                </label>
                                <input id="referral-search" type="search" value={q} onChange={(e) => setQ(e.target.value)} className={inputClass} />
                            </div>
                            <Button type="submit" size="sm" className="mb-0.5">
                                Search
                            </Button>
                        </form>
                    </div>

                    <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b border-neutral-200 bg-neutral-50">
                                <tr>
                                    <th className="px-4 py-2 font-medium text-neutral-500">Referrer</th>
                                    <th className="px-4 py-2 font-medium text-neutral-500">Invited</th>
                                    <th className="px-4 py-2 font-medium text-neutral-500">Share</th>
                                    <th className="px-4 py-2 font-medium text-neutral-500">Earned</th>
                                    <th className="px-4 py-2 font-medium text-neutral-500">Status</th>
                                    <th className="px-4 py-2 font-medium text-neutral-500">Joined</th>
                                </tr>
                            </thead>
                            <tbody>
                                {referrals.length === 0 && (
                                    <tr>
                                        <td colSpan={6} className="px-4 py-3 text-neutral-500">
                                            No referrals match.
                                        </td>
                                    </tr>
                                )}
                                {referrals.map((r) => (
                                    <tr key={r.id} className="border-b border-neutral-100 align-top last:border-0">
                                        <td className="px-4 py-2">
                                            <PersonLink person={r.referrer} />
                                        </td>
                                        <td className="px-4 py-2">
                                            <PersonLink person={r.referred} />
                                        </td>
                                        <td className="px-4 py-2 text-neutral-600">
                                            {r.commissionPercent}%
                                            {r.commissionEndsAt && (
                                                <span className="text-caption block text-neutral-500">until {formatDate(r.commissionEndsAt)}</span>
                                            )}
                                        </td>
                                        <td className="px-4 py-2 text-neutral-900 tabular-nums">{formatMoney(r.earned)}</td>
                                        <td className="px-4 py-2">
                                            <StatusPill status={r.status} label={r.statusLabel} />
                                        </td>
                                        <td className="px-4 py-2 whitespace-nowrap text-neutral-600">{formatDate(r.joinedAt)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <PaginationLinks pagination={pagination} label="Referrals" />
                </section>
            </div>
        </>
    );
}

AdminReferrals.layout = (page: ReactElement) => <AdminLayout pageTitle="Referrals">{page as ReactNode}</AdminLayout>;
