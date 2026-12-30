import { Head, useForm } from '@inertiajs/react';
import { type FormEvent, type ReactElement, type ReactNode, useMemo, useState } from 'react';

import { inputClass } from '@/lib/admin';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AdminLayout from '@/layouts/admin-layout';
import { cn } from '@/lib/utils';

export interface CountrySetting {
    code: string;
    name: string;
    registrationEnabled: boolean;
    earningEnabled: boolean;
    advertisingEnabled: boolean;
    depositsEnabled: boolean;
    withdrawalsEnabled: boolean;
    minimumAge: number;
    notes: string | null;
}

interface ConfigRow {
    label: string;
    value: string;
    env: string;
}

interface MethodRow {
    key: string;
    label: string;
    enabled: boolean;
    countries: string;
    manualReady?: boolean;
    onlineReady?: boolean;
}

export interface AdminSettingsProps {
    countries: CountrySetting[];
    config: { campaigns: ConfigRow[]; payouts: ConfigRow[]; referrals: ConfigRow[] };
    payoutMethods: MethodRow[];
    depositMethods: MethodRow[];
}

const FLAGS = [
    { key: 'registrationEnabled', field: 'registration_enabled', label: 'Sign-up' },
    { key: 'earningEnabled', field: 'earning_enabled', label: 'Earning' },
    { key: 'advertisingEnabled', field: 'advertising_enabled', label: 'Advertising' },
    { key: 'depositsEnabled', field: 'deposits_enabled', label: 'Deposits' },
    { key: 'withdrawalsEnabled', field: 'withdrawals_enabled', label: 'Payouts' },
] as const;

type FlagField = (typeof FLAGS)[number]['field'];

function anyOn(country: CountrySetting): boolean {
    return FLAGS.some((flag) => country[flag.key]);
}

function CountryEditor({ country, onClose }: { country: CountrySetting; onClose: () => void }) {
    const { data, setData, put, processing, errors } = useForm({
        registration_enabled: country.registrationEnabled,
        earning_enabled: country.earningEnabled,
        advertising_enabled: country.advertisingEnabled,
        deposits_enabled: country.depositsEnabled,
        withdrawals_enabled: country.withdrawalsEnabled,
        minimum_age: country.minimumAge,
        notes: country.notes ?? '',
        reason: '',
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        put(`/admin/settings/countries/${country.code}`, { preserveScroll: true, onSuccess: onClose });
    }

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>
                            {country.name} ({country.code})
                        </DialogTitle>
                        <DialogDescription>
                            Changes apply straight away to everyone in this country and are recorded in the audit log.
                        </DialogDescription>
                    </DialogHeader>
                    <fieldset className="space-y-2">
                        <legend className="text-label text-neutral-700">Allowed</legend>
                        {FLAGS.map((flag) => (
                            <label key={flag.field} className="text-body-sm flex items-center gap-2 text-neutral-700">
                                <input
                                    type="checkbox"
                                    checked={data[flag.field]}
                                    onChange={(e) => setData(flag.field as FlagField, e.target.checked)}
                                />
                                {flag.label}
                            </label>
                        ))}
                    </fieldset>
                    <div>
                        <label htmlFor="minimum-age" className="text-label block text-neutral-700">
                            Minimum age
                        </label>
                        <input
                            id="minimum-age"
                            type="number"
                            min={13}
                            max={99}
                            value={data.minimum_age}
                            onChange={(e) => setData('minimum_age', Number(e.target.value))}
                            className={inputClass}
                        />
                        {errors.minimum_age && <p className="text-body-sm mt-1.5 text-danger-text">{errors.minimum_age}</p>}
                    </div>
                    <div>
                        <label htmlFor="country-notes" className="text-label block text-neutral-700">
                            Notes (staff only)
                        </label>
                        <textarea
                            id="country-notes"
                            rows={2}
                            value={data.notes}
                            onChange={(e) => setData('notes', e.target.value)}
                            className={inputClass}
                        />
                    </div>
                    <div>
                        <label htmlFor="country-reason" className="text-label block text-neutral-700">
                            Reason for this change
                        </label>
                        <input
                            id="country-reason"
                            required
                            minLength={10}
                            value={data.reason}
                            onChange={(e) => setData('reason', e.target.value)}
                            className={inputClass}
                        />
                        {errors.reason && <p className="text-body-sm mt-1.5 text-danger-text">{errors.reason}</p>}
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="secondary" onClick={onClose}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={processing || data.reason.trim().length < 10}>
                            Save country settings
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function ConfigTable({ title, rows }: { title: string; rows: ConfigRow[] }) {
    return (
        <div className="rounded-lg border border-neutral-200 bg-white">
            <h3 className="text-h4 border-b border-neutral-200 px-4 py-3 text-neutral-900">{title}</h3>
            <dl className="divide-y divide-neutral-100">
                {rows.map((row) => (
                    <div key={row.label} className="px-4 py-2">
                        <dt className="text-body-sm text-neutral-500">{row.label}</dt>
                        <dd className="text-body-sm text-neutral-900">{row.value}</dd>
                        <dd className="text-caption font-mono text-neutral-400">{row.env}</dd>
                    </div>
                ))}
            </dl>
        </div>
    );
}

function YesNo({ value }: { value: boolean | undefined }) {
    return <span className={value ? 'text-status-success-text' : 'text-neutral-400'}>{value ? 'Yes' : 'No'}</span>;
}

export default function AdminSettings({ countries, config, payoutMethods, depositMethods }: AdminSettingsProps) {
    const [query, setQuery] = useState('');
    const [onlyOn, setOnlyOn] = useState(true);
    const [editing, setEditing] = useState<CountrySetting | null>(null);

    const enabledCount = useMemo(() => countries.filter(anyOn).length, [countries]);
    const visible = useMemo(() => {
        const needle = query.trim().toLowerCase();
        return countries.filter((country) => {
            if (needle) {
                return country.name.toLowerCase().includes(needle) || country.code.toLowerCase() === needle;
            }
            return onlyOn ? anyOn(country) : true;
        });
    }, [countries, query, onlyOn]);

    return (
        <>
            <Head title="Settings" />
            <div className="space-y-8">
                <div>
                    <h1 className="text-h1 text-neutral-900">Settings</h1>
                    <p className="text-body mt-1 text-neutral-600">
                        Country settings can be changed here. The rest come from the server's .env file and need a deploy to change; the setting name
                        is shown under each value.
                    </p>
                </div>

                <section className="space-y-3">
                    <h2 className="text-h3 text-neutral-900">Countries</h2>
                    <p className="text-body-sm text-neutral-600">
                        {enabledCount === 0
                            ? 'No country has anything switched on yet, so nobody can sign up.'
                            : `${enabledCount} ${enabledCount === 1 ? 'country has' : 'countries have'} something switched on.`}
                    </p>
                    <div className="flex flex-wrap items-end gap-4">
                        <div className="w-full max-w-xs">
                            <label htmlFor="country-search" className="text-label block text-neutral-700">
                                Find a country
                            </label>
                            <input
                                id="country-search"
                                type="search"
                                placeholder="Nepal or NP"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                className={inputClass}
                            />
                        </div>
                        <label className="text-body-sm flex items-center gap-2 pb-2 text-neutral-700">
                            <input type="checkbox" checked={onlyOn} onChange={(e) => setOnlyOn(e.target.checked)} />
                            Only countries with something on
                        </label>
                    </div>

                    <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b border-neutral-200 bg-neutral-50">
                                <tr>
                                    <th className="px-4 py-2 font-medium text-neutral-500">Country</th>
                                    {FLAGS.map((flag) => (
                                        <th key={flag.key} className="px-3 py-2 font-medium text-neutral-500">
                                            {flag.label}
                                        </th>
                                    ))}
                                    <th className="px-3 py-2 font-medium text-neutral-500">Min. age</th>
                                    <th className="px-3 py-2">
                                        <span className="sr-only">Edit</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {visible.length === 0 && (
                                    <tr>
                                        <td colSpan={FLAGS.length + 3} className="px-4 py-3 text-neutral-500">
                                            {query ? 'No country matches.' : 'Search for a country to switch something on.'}
                                        </td>
                                    </tr>
                                )}
                                {visible.map((country) => (
                                    <tr key={country.code} className="border-b border-neutral-100 last:border-0">
                                        <td className="px-4 py-2 text-neutral-900">
                                            {country.name} <span className="text-neutral-500">({country.code})</span>
                                            {country.notes && <span className="text-caption block text-neutral-500">{country.notes}</span>}
                                        </td>
                                        {FLAGS.map((flag) => (
                                            <td key={flag.key} className={cn('px-3 py-2')}>
                                                <YesNo value={country[flag.key]} />
                                            </td>
                                        ))}
                                        <td className="px-3 py-2 text-neutral-600">{country.minimumAge}</td>
                                        <td className="px-3 py-2 text-right">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="secondary"
                                                aria-label={`Edit ${country.name}`}
                                                onClick={() => setEditing(country)}
                                            >
                                                Edit
                                            </Button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>

                {editing && <CountryEditor key={editing.code} country={editing} onClose={() => setEditing(null)} />}

                <section className="space-y-3">
                    <h2 className="text-h3 text-neutral-900">Fees and limits</h2>
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                        <ConfigTable title="Campaigns" rows={config.campaigns} />
                        <ConfigTable title="Payouts" rows={config.payouts} />
                        <ConfigTable title="Referrals" rows={config.referrals} />
                    </div>
                </section>

                <section className="space-y-3">
                    <h2 className="text-h3 text-neutral-900">Payment methods</h2>
                    <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
                        <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
                            <table className="w-full text-left text-sm">
                                <caption className="text-h4 border-b border-neutral-200 px-4 py-3 text-left text-neutral-900">Payout methods</caption>
                                <thead className="border-b border-neutral-200 bg-neutral-50">
                                    <tr>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Method</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">On</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Where</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {payoutMethods.map((method) => (
                                        <tr key={method.key} className="border-b border-neutral-100 last:border-0">
                                            <td className="px-4 py-2 text-neutral-900">{method.label}</td>
                                            <td className="px-4 py-2">
                                                <YesNo value={method.enabled} />
                                            </td>
                                            <td className="px-4 py-2 text-neutral-600">{method.countries}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
                            <table className="w-full text-left text-sm">
                                <caption className="text-h4 border-b border-neutral-200 px-4 py-3 text-left text-neutral-900">
                                    Deposit methods
                                </caption>
                                <thead className="border-b border-neutral-200 bg-neutral-50">
                                    <tr>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Method</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Manual ready</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Online ready</th>
                                        <th className="px-4 py-2 font-medium text-neutral-500">Where</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {depositMethods.map((method) => (
                                        <tr key={method.key} className="border-b border-neutral-100 last:border-0">
                                            <td className="px-4 py-2 text-neutral-900">{method.label}</td>
                                            <td className="px-4 py-2">
                                                <YesNo value={method.manualReady} />
                                            </td>
                                            <td className="px-4 py-2">
                                                <YesNo value={method.onlineReady} />
                                            </td>
                                            <td className="px-4 py-2 text-neutral-600">{method.countries}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <p className="text-caption text-neutral-500">
                        A deposit method shows as manual ready once its receiving account is set, and online ready once the gateway keys and exchange
                        rate are set.
                    </p>
                </section>
            </div>
        </>
    );
}

AdminSettings.layout = (page: ReactElement) => <AdminLayout pageTitle="Settings">{page as ReactNode}</AdminLayout>;
