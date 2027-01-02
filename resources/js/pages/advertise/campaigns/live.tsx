import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { WorkerAudienceFields } from '@/components/domain/worker-audience-fields';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { exceedsBalance, formatMoney, isoToLocalInput, localInputToIso, topUpCost } from '@/lib/format';
import type { CampaignDetail, MoneyAmount, WorkerAudience, WorkerLevelRule } from '@/types/campaigns';

interface LiveFormValues {
    add_slots: string;
    ends_at: string;
    countries: string[];
    worker_audience: WorkerAudience;
    min_worker_level: string;
    daily_limit: string;
}

interface LiveCampaignProps {
    campaign: CampaignDetail;
    values: LiveFormValues;
    balances: { available: MoneyAmount; reserved: MoneyAmount };
    countryOptions: { code: string; name: string }[];
    limits: { maxTopUpSlots: number; levels: WorkerLevelRule[] };
}

const inputClass = 'focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900';

export default function LiveCampaign({ campaign, values, balances, countryOptions, limits }: LiveCampaignProps) {
    const { data, setData, patch, processing, errors, transform } = useForm<LiveFormValues>({
        ...values,
        ends_at: isoToLocalInput(values.ends_at),
    });
    const generalError = (errors as Record<string, string | undefined>).campaign;
    const cost = data.add_slots !== '0' ? topUpCost(campaign.costPerTask, data.add_slots) : null;
    const tooMuch = cost !== null && exceedsBalance(cost, balances.available);

    transform((form) => ({ ...form, ends_at: localInputToIso(form.ends_at) }));

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        patch(`/advertise/campaigns/${campaign.id}/live`, { preserveScroll: true });
    }

    function toggleCountry(code: string) {
        setData('countries', data.countries.includes(code) ? data.countries.filter((c) => c !== code) : [...data.countries, code]);
    }

    return (
        <>
            <Head title={`Change ${campaign.title}`} />

            <div className="max-w-2xl space-y-6">
                <Link href={`/advertise/campaigns/${campaign.id}`} className="text-body-sm focus-ring rounded-sm text-brand-700">
                    &larr; {campaign.title}
                </Link>

                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Change running campaign</h1>
                    <p className="text-body text-neutral-600">
                        Add slots, move the end date or change who can do it. The task itself and the reward stay as we approved them. To change
                        those, copy the campaign into a new draft.
                    </p>
                </div>

                {generalError && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {generalError}
                    </p>
                )}

                <form onSubmit={handleSubmit} className="space-y-5 rounded-lg border border-neutral-200 bg-white p-6">
                    <div>
                        <label htmlFor="add_slots" className="text-label block text-neutral-700">
                            Slots to add
                        </label>
                        <input
                            id="add_slots"
                            type="number"
                            min={0}
                            max={limits.maxTopUpSlots}
                            value={data.add_slots}
                            onChange={(e) => setData('add_slots', e.target.value)}
                            aria-describedby="add-slots-hint"
                            className={inputClass}
                        />
                        <p id="add-slots-hint" className="text-caption mt-1.5 text-neutral-500">
                            Now {campaign.slots} slots, {campaign.approvedCount} approved. Each slot costs {formatMoney(campaign.costPerTask)}
                            {campaign.platformFee.atomic !== '0' ? `, the ${campaign.platformFeePercent}% Ellipzo fee included` : ''}. Your
                            advertising balance: {formatMoney(balances.available)}.
                        </p>
                        {cost && (
                            <p className={`text-body-sm mt-1.5 ${tooMuch ? 'text-danger-text' : 'text-neutral-700'}`} data-testid="top-up-cost">
                                {tooMuch
                                    ? `These slots cost ${cost} USD, more than your advertising balance. Add funds first, or add fewer slots.`
                                    : `We reserve ${cost} USD from your advertising balance when you save. Anything unused comes back when the campaign finishes.`}
                            </p>
                        )}
                        {errors.add_slots && <p className="text-body-sm mt-1.5 text-danger-text">{errors.add_slots}</p>}
                    </div>

                    <div>
                        <label htmlFor="ends_at" className="text-label block text-neutral-700">
                            End (optional)
                        </label>
                        <input
                            id="ends_at"
                            type="datetime-local"
                            value={data.ends_at}
                            onChange={(e) => setData('ends_at', e.target.value)}
                            className={inputClass}
                        />
                        <p className="text-caption mt-1.5 text-neutral-500">Leave empty to run until every slot is done.</p>
                        {errors.ends_at && <p className="text-body-sm mt-1.5 text-danger-text">{errors.ends_at}</p>}
                    </div>

                    <fieldset>
                        <legend className="text-label text-neutral-700">Countries</legend>
                        <p className="text-caption mt-1 text-neutral-500">
                            Leave all unticked to show the task in every country we support. Proofs already sent stay as they are.
                        </p>
                        <div className="mt-2 grid max-h-48 grid-cols-2 gap-2 overflow-y-auto sm:grid-cols-3">
                            {countryOptions.map((country) => (
                                <label key={country.code} className="text-body-sm flex items-center gap-2 text-neutral-700">
                                    <input
                                        type="checkbox"
                                        checked={data.countries.includes(country.code)}
                                        onChange={() => toggleCountry(country.code)}
                                    />
                                    {country.name}
                                </label>
                            ))}
                        </div>
                        {errors.countries && <p className="text-body-sm mt-1.5 text-danger-text">{errors.countries}</p>}
                    </fieldset>

                    <WorkerAudienceFields
                        audience={data.worker_audience}
                        minLevel={data.min_worker_level}
                        levels={limits.levels}
                        onAudienceChange={(value) => setData('worker_audience', value)}
                        onMinLevelChange={(value) => setData('min_worker_level', value)}
                        dailyLimit={data.daily_limit}
                        onDailyLimitChange={(value) => setData('daily_limit', value)}
                        errors={errors}
                    />

                    <Button type="submit" isLoading={processing} disabled={tooMuch}>
                        Save changes
                    </Button>
                </form>
            </div>
        </>
    );
}

LiveCampaign.layout = (page: ReactElement) => <AppLayout pageTitle="Campaign">{page as ReactNode}</AppLayout>;
