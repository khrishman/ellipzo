import { Head, router } from '@inertiajs/react';
import { type FormEvent, type ReactElement, type ReactNode, useState } from 'react';

import { AuditTable, PaginationLinks } from '@/components/domain/admin-widgets';
import { inputClass } from '@/lib/admin';
import { Button } from '@/components/ui/button';
import AdminLayout from '@/layouts/admin-layout';
import type { AuditRow, Pagination } from '@/types/admin';

interface Filters {
    action: string;
    entity: string;
    actor: string;
    from: string;
    to: string;
}

export interface AdminAuditProps {
    events: AuditRow[];
    pagination: Pagination;
    filters: Filters;
    actionOptions: Record<string, string>;
    entityOptions: Record<string, string>;
}

const EMPTY: Filters = { action: '', entity: '', actor: '', from: '', to: '' };

export default function AdminAudit({ events, pagination, filters, actionOptions, entityOptions }: AdminAuditProps) {
    const [form, setForm] = useState<Filters>(filters);

    function go(next: Filters) {
        const params: Record<string, string> = {};
        (Object.keys(next) as (keyof Filters)[]).forEach((key) => {
            if (next[key].trim()) params[key] = next[key].trim();
        });
        router.get('/admin/audit', params, { preserveScroll: true, preserveState: true });
    }

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        go(form);
    }

    return (
        <>
            <Head title="Audit log" />
            <div className="space-y-6">
                <div>
                    <h1 className="text-h1 text-neutral-900">Audit log</h1>
                    <p className="text-body mt-1 text-neutral-600">Every recorded staff action, newest first. Entries can't be edited or removed.</p>
                </div>

                <form
                    onSubmit={handleSubmit}
                    className="grid grid-cols-1 gap-4 rounded-lg border border-neutral-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-6"
                >
                    <div>
                        <label htmlFor="audit-action" className="text-label block text-neutral-700">
                            Action
                        </label>
                        <select
                            id="audit-action"
                            value={form.action}
                            onChange={(e) => setForm({ ...form, action: e.target.value })}
                            className={inputClass}
                        >
                            <option value="">Any action</option>
                            {Object.entries(actionOptions).map(([value, label]) => (
                                <option key={value} value={value}>
                                    {label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label htmlFor="audit-entity" className="text-label block text-neutral-700">
                            On
                        </label>
                        <select
                            id="audit-entity"
                            value={form.entity}
                            onChange={(e) => setForm({ ...form, entity: e.target.value })}
                            className={inputClass}
                        >
                            <option value="">Anything</option>
                            {Object.entries(entityOptions).map(([value, label]) => (
                                <option key={value} value={value}>
                                    {label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label htmlFor="audit-actor" className="text-label block text-neutral-700">
                            Staff name or email
                        </label>
                        <input
                            id="audit-actor"
                            type="search"
                            value={form.actor}
                            onChange={(e) => setForm({ ...form, actor: e.target.value })}
                            className={inputClass}
                        />
                    </div>
                    <div>
                        <label htmlFor="audit-from" className="text-label block text-neutral-700">
                            From
                        </label>
                        <input
                            id="audit-from"
                            type="date"
                            value={form.from}
                            onChange={(e) => setForm({ ...form, from: e.target.value })}
                            className={inputClass}
                        />
                    </div>
                    <div>
                        <label htmlFor="audit-to" className="text-label block text-neutral-700">
                            To
                        </label>
                        <input
                            id="audit-to"
                            type="date"
                            value={form.to}
                            onChange={(e) => setForm({ ...form, to: e.target.value })}
                            className={inputClass}
                        />
                    </div>
                    <div className="flex items-end gap-2">
                        <Button type="submit" size="sm">
                            Filter
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            onClick={() => {
                                setForm(EMPTY);
                                go(EMPTY);
                            }}
                        >
                            Clear
                        </Button>
                    </div>
                </form>

                <AuditTable events={events} emptyText="No staff actions match." />
                <PaginationLinks pagination={pagination} label="Audit log" />
            </div>
        </>
    );
}

AdminAudit.layout = (page: ReactElement) => <AdminLayout pageTitle="Audit log">{page as ReactNode}</AdminLayout>;
