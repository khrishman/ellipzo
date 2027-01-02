import { Head } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactElement, ReactNode } from 'react';

import AdminLayout from '@/layouts/admin-layout';

interface ExportOption {
    type: string;
    label: string;
    description: string;
}

interface AdminExportsProps {
    exports: ExportOption[];
    maxRows: number;
}

const inputClass = 'focus-ring mt-1 block rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900';

export default function AdminExports({ exports, maxRows }: AdminExportsProps) {
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');

    function href(type: string): string {
        const params = new URLSearchParams();

        if (from) {
            params.set('from', from);
        }

        if (to) {
            params.set('to', to);
        }

        const query = params.toString();

        return `/admin/exports/${type}${query ? `?${query}` : ''}`;
    }

    return (
        <>
            <Head title="Exports" />

            <div className="max-w-3xl space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Exports</h1>
                    <p className="text-body text-neutral-600">
                        Download CSV files for your records or a spreadsheet. Each file holds up to {maxRows.toLocaleString()} rows, and every
                        download is written to the audit log. Dates are in UTC.
                    </p>
                </div>

                <div className="flex flex-wrap gap-4 rounded-lg border border-neutral-200 bg-white p-4">
                    <div>
                        <label htmlFor="export-from" className="text-label block text-neutral-700">
                            From (optional)
                        </label>
                        <input id="export-from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} className={inputClass} />
                    </div>
                    <div>
                        <label htmlFor="export-to" className="text-label block text-neutral-700">
                            To (optional)
                        </label>
                        <input id="export-to" type="date" value={to} onChange={(e) => setTo(e.target.value)} className={inputClass} />
                    </div>
                </div>

                {exports.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">Your role has no exports.</p>
                ) : (
                    <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                        {exports.map((option) => (
                            <li key={option.type} className="flex flex-wrap items-center justify-between gap-3 p-4">
                                <div className="space-y-1">
                                    <p className="text-body font-medium text-neutral-900">{option.label}</p>
                                    <p className="text-body-sm text-neutral-600">{option.description}</p>
                                </div>
                                <a
                                    href={href(option.type)}
                                    className="focus-ring text-body-sm rounded-md border border-neutral-300 px-3 py-1.5 font-medium text-neutral-900 hover:bg-neutral-50"
                                >
                                    Download CSV
                                </a>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

AdminExports.layout = (page: ReactElement) => <AdminLayout pageTitle="Exports">{page as ReactNode}</AdminLayout>;
