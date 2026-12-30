import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { AuditTable, StatCard } from '@/components/domain/admin-widgets';
import AdminLayout from '@/layouts/admin-layout';
import { formatMoney } from '@/lib/format';
import type { AuditRow, BalanceRow } from '@/types/admin';
import type { MoneyAmount } from '@/types/campaigns';

interface UserStats {
    total: number;
    newToday: number;
    newLast7Days: number;
    staff: number;
    byStatus: { status: string; label: string; count: number }[];
}

interface Queue {
    key: string;
    label: string;
    count: number;
    amount?: MoneyAmount;
    href: string;
}

interface ActivityDay {
    date: string;
    signups: number;
    tasksApproved: number;
    campaignsCreated: number;
}

interface MoneyStats {
    balances: BalanceRow[];
    paidOutLast30Days: MoneyAmount;
    depositedLast30Days: MoneyAmount;
    activeCampaigns: number;
}

export interface AdminOverviewProps {
    users: UserStats;
    queues: Queue[];
    activity: ActivityDay[];
    money: MoneyStats | null;
    recentAudit: AuditRow[] | null;
    canViewUsers: boolean;
}

const dayFormatter = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });

export default function AdminOverview({ users, queues, activity, money, recentAudit, canViewUsers }: AdminOverviewProps) {
    const waiting = queues.reduce((sum, queue) => sum + queue.count, 0);
    const busiest = Math.max(1, ...activity.map((day) => Math.max(day.signups, day.tasksApproved, day.campaignsCreated)));

    return (
        <>
            <Head title="Admin overview" />
            <div className="space-y-8">
                <div>
                    <h1 className="text-h1 text-neutral-900">Overview</h1>
                    <p className="text-body mt-1 text-neutral-600">
                        {queues.length === 0
                            ? 'Live numbers from the database.'
                            : waiting === 0
                              ? 'Nothing is waiting on staff right now.'
                              : `${waiting} ${waiting === 1 ? 'item is' : 'items are'} waiting on staff.`}
                    </p>
                </div>

                {queues.length > 0 && (
                    <section aria-labelledby="queues-heading" className="space-y-3">
                        <h2 id="queues-heading" className="text-h3 text-neutral-900">
                            Waiting on staff
                        </h2>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            {queues.map((queue) => (
                                <StatCard
                                    key={queue.key}
                                    label={queue.label}
                                    value={queue.count}
                                    hint={queue.amount ? `${formatMoney(queue.amount)} in total` : undefined}
                                    href={queue.href}
                                />
                            ))}
                        </div>
                    </section>
                )}

                <section aria-labelledby="users-heading" className="space-y-3">
                    <div className="flex items-center justify-between">
                        <h2 id="users-heading" className="text-h3 text-neutral-900">
                            Users
                        </h2>
                        {canViewUsers && (
                            <Link href="/admin/users" className="focus-ring text-body-sm font-medium text-brand-700 hover:underline">
                                Open users →
                            </Link>
                        )}
                    </div>
                    <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
                        <StatCard label="Total registered users" value={users.total} />
                        <StatCard label="Joined today" value={users.newToday} />
                        <StatCard label="Joined in the last 7 days" value={users.newLast7Days} />
                        <StatCard label="Total staff members" value={users.staff} />
                    </div>
                    <ul className="flex flex-wrap gap-2" aria-label="Users by account status">
                        {users.byStatus.map((row) => (
                            <li key={row.status} className="text-body-sm rounded-full border border-neutral-200 bg-white px-3 py-1 text-neutral-700">
                                {row.label}: <span className="font-medium text-neutral-900">{row.count}</span>
                            </li>
                        ))}
                    </ul>
                </section>

                {money && (
                    <section aria-labelledby="money-heading" className="space-y-3">
                        <h2 id="money-heading" className="text-h3 text-neutral-900">
                            Money
                        </h2>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <StatCard label="Paid out in the last 30 days" value={formatMoney(money.paidOutLast30Days)} />
                            <StatCard label="Deposited in the last 30 days" value={formatMoney(money.depositedLast30Days)} />
                            <StatCard label="Live campaigns" value={money.activeCampaigns} />
                        </div>
                        <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
                            <table className="w-full text-left text-sm">
                                <caption className="sr-only">Balances across all accounts</caption>
                                <thead className="border-b border-neutral-200 bg-neutral-50">
                                    <tr>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Balance type</th>
                                        <th className="px-4 py-2 text-right font-medium text-neutral-500">Total across all accounts</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {money.balances.map((row) => (
                                        <tr key={row.accountType} className="border-b border-neutral-100 last:border-0">
                                            <td className="px-4 py-2 text-neutral-900">{row.label}</td>
                                            <td className="px-4 py-2 text-right text-neutral-900 tabular-nums">{formatMoney(row.amount)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <p className="text-caption text-neutral-500">
                            Totals are added up from the ledger. Platform fee is Ellipzo's earned fee balance.
                        </p>
                    </section>
                )}

                <section aria-labelledby="activity-heading" className="space-y-3">
                    <h2 id="activity-heading" className="text-h3 text-neutral-900">
                        Last 14 days
                    </h2>
                    <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b border-neutral-200 bg-neutral-50">
                                <tr>
                                    <th className="px-4 py-2 font-medium text-neutral-500">Day (UTC)</th>
                                    <th className="px-4 py-2 font-medium text-neutral-500">New users</th>
                                    <th className="px-4 py-2 font-medium text-neutral-500">Task proofs approved</th>
                                    <th className="px-4 py-2 font-medium text-neutral-500">Campaigns created</th>
                                </tr>
                            </thead>
                            <tbody>
                                {[...activity].reverse().map((day) => (
                                    <tr key={day.date} className="border-b border-neutral-100 last:border-0">
                                        <td className="px-4 py-2 whitespace-nowrap text-neutral-600">
                                            {dayFormatter.format(new Date(`${day.date}T00:00:00Z`))}
                                        </td>
                                        {[day.signups, day.tasksApproved, day.campaignsCreated].map((count, index) => (
                                            <td key={index} className="px-4 py-2">
                                                <div className="flex items-center gap-2">
                                                    <span className="w-8 text-neutral-900 tabular-nums">{count}</span>
                                                    <span
                                                        aria-hidden="true"
                                                        className="h-2 rounded-full bg-brand-200"
                                                        style={{ width: `${Math.round((count / busiest) * 80)}px` }}
                                                    />
                                                </div>
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>

                {recentAudit && (
                    <section aria-labelledby="audit-heading" className="space-y-3">
                        <div className="flex items-center justify-between">
                            <h2 id="audit-heading" className="text-h3 text-neutral-900">
                                Recent staff actions
                            </h2>
                            <Link href="/admin/audit" className="focus-ring text-body-sm font-medium text-brand-700 hover:underline">
                                Open audit log →
                            </Link>
                        </div>
                        <AuditTable events={recentAudit} />
                    </section>
                )}
            </div>
        </>
    );
}

AdminOverview.layout = (page: ReactElement) => <AdminLayout pageTitle="Overview">{page as ReactNode}</AdminLayout>;
