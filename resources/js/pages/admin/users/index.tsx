import { Head, Link, router } from '@inertiajs/react';
import { type FormEvent, type ReactElement, type ReactNode, useState } from 'react';

import { PaginationLinks } from '@/components/domain/admin-widgets';
import { inputClass, roleLabel } from '@/lib/admin';
import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import AdminLayout from '@/layouts/admin-layout';
import { formatDate } from '@/lib/format';
import type { Option, Pagination } from '@/types/admin';

export interface AdminUserSummary {
    id: number;
    name: string;
    email: string;
    username: string | null;
    countryCode: string | null;
    status: string;
    statusLabel: string;
    role: string | null;
    emailVerified: boolean;
    joinedAt: string | null;
}

interface Filters {
    q: string;
    status: string;
    country: string;
    staff: boolean;
}

interface AdminUsersProps {
    users: AdminUserSummary[];
    pagination: Pagination;
    filters: Filters;
    statusOptions: Option[];
}

const statusTone: Record<string, string> = { active: 'active', limited: 'pending', suspended: 'rejected', closed: 'ended' };

export default function AdminUsers({ users, pagination, filters, statusOptions }: AdminUsersProps) {
    const [form, setForm] = useState<Filters>(filters);

    function search(next: Filters) {
        const params: Record<string, string> = {};
        if (next.q.trim()) params.q = next.q.trim();
        if (next.status) params.status = next.status;
        if (next.country.trim()) params.country = next.country.trim().toUpperCase();
        if (next.staff) params.staff = '1';
        router.get('/admin/users', params, { preserveScroll: true, preserveState: true });
    }

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        search(form);
    }

    return (
        <>
            <Head title="Users" />
            <div className="space-y-6">
                <div>
                    <h1 className="text-h1 text-neutral-900">Users</h1>
                    <p className="text-body mt-1 text-neutral-600">Find an account to see its balances, activity and history.</p>
                </div>

                <form
                    onSubmit={handleSubmit}
                    className="grid grid-cols-1 gap-4 rounded-lg border border-neutral-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-5"
                >
                    <div className="lg:col-span-2">
                        <label htmlFor="user-search" className="text-label block text-neutral-700">
                            Search
                        </label>
                        <input
                            id="user-search"
                            type="search"
                            placeholder="Name, email, username, ID or referral code"
                            value={form.q}
                            onChange={(e) => setForm({ ...form, q: e.target.value })}
                            className={inputClass}
                        />
                    </div>
                    <div>
                        <label htmlFor="user-status" className="text-label block text-neutral-700">
                            Status
                        </label>
                        <select
                            id="user-status"
                            value={form.status}
                            onChange={(e) => setForm({ ...form, status: e.target.value })}
                            className={inputClass}
                        >
                            <option value="">Any status</option>
                            {statusOptions.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label htmlFor="user-country" className="text-label block text-neutral-700">
                            Country code
                        </label>
                        <input
                            id="user-country"
                            type="text"
                            maxLength={2}
                            placeholder="NP"
                            value={form.country}
                            onChange={(e) => setForm({ ...form, country: e.target.value })}
                            className={inputClass}
                        />
                    </div>
                    <div className="flex flex-col justify-end gap-2">
                        <label className="text-body-sm flex items-center gap-2 text-neutral-700">
                            <input type="checkbox" checked={form.staff} onChange={(e) => setForm({ ...form, staff: e.target.checked })} />
                            Staff only
                        </label>
                        <div className="flex gap-2">
                            <Button type="submit" size="sm">
                                Search
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                onClick={() => {
                                    const empty = { q: '', status: '', country: '', staff: false };
                                    setForm(empty);
                                    search(empty);
                                }}
                            >
                                Clear
                            </Button>
                        </div>
                    </div>
                </form>

                <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-neutral-200 bg-neutral-50">
                            <tr>
                                <th className="px-4 py-2 font-medium text-neutral-500">User</th>
                                <th className="px-4 py-2 font-medium text-neutral-500">Username</th>
                                <th className="px-4 py-2 font-medium text-neutral-500">Country</th>
                                <th className="px-4 py-2 font-medium text-neutral-500">Status</th>
                                <th className="px-4 py-2 font-medium text-neutral-500">Joined</th>
                            </tr>
                        </thead>
                        <tbody>
                            {users.length === 0 && (
                                <tr>
                                    <td colSpan={5} className="px-4 py-3 text-neutral-500">
                                        No users match.
                                    </td>
                                </tr>
                            )}
                            {users.map((user) => (
                                <tr key={user.id} className="border-b border-neutral-100 last:border-0">
                                    <td className="px-4 py-2">
                                        <Link href={`/admin/users/${user.id}`} className="focus-ring font-medium text-brand-700 hover:underline">
                                            {user.name}
                                        </Link>
                                        <span className="text-caption block text-neutral-500">
                                            #{user.id} &middot; {user.email}
                                            {!user.emailVerified && ' (not verified)'}
                                        </span>
                                        {user.role && (
                                            <span className="text-caption mt-0.5 inline-flex rounded-full bg-brand-50 px-2 py-0.5 font-medium text-brand-700">
                                                {roleLabel(user.role)}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-4 py-2 text-neutral-600">{user.username ?? '-'}</td>
                                    <td className="px-4 py-2 text-neutral-600">{user.countryCode ?? '-'}</td>
                                    <td className="px-4 py-2">
                                        <StatusPill status={statusTone[user.status] ?? user.status} label={user.statusLabel} />
                                    </td>
                                    <td className="px-4 py-2 whitespace-nowrap text-neutral-600">{formatDate(user.joinedAt)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <PaginationLinks pagination={pagination} label="Users" />
            </div>
        </>
    );
}

AdminUsers.layout = (page: ReactElement) => <AdminLayout pageTitle="Users">{page as ReactNode}</AdminLayout>;
