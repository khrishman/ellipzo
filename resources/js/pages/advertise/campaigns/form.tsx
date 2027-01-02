import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { WorkerAudienceFields } from '@/components/domain/worker-audience-fields';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { campaignCostPreview, isoToLocalInput, localInputToIso } from '@/lib/format';
import type { PlatformFeeSetting } from '@/lib/format';
import type { WorkerAudience, WorkerLevelRule } from '@/types/campaigns';

interface CampaignFormValues {
    title: string;
    instructions: string;
    proof_instructions: string;
    task_url: string;
    reward: string;
    slots: string;
    starts_at: string;
    ends_at: string;
    review_days: string;
    proof_images_required: string;
    countries: string[];
    worker_audience: WorkerAudience;
    min_worker_level: string;
    daily_limit: string;
}

interface CampaignFormProps {
    campaign: { id: string; status: string; reviewNote: string | null } | null;
    values: CampaignFormValues | null;
    countryOptions: { code: string; name: string }[];
    limits: {
        minReward: string;
        maxReward: string;
        maxSlots: number;
        reviewDays: { default: number; min: number; max: number };
        maxProofImages: number;
        platformFee: PlatformFeeSetting;
        levels?: WorkerLevelRule[];
    };
}

const inputClass = 'focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900';

export default function CampaignForm({ campaign, values, countryOptions, limits }: CampaignFormProps) {
    const isEdit = campaign !== null;
    const { data, setData, post, patch, processing, errors, transform } = useForm<CampaignFormValues>({
        title: values?.title ?? '',
        instructions: values?.instructions ?? '',
        proof_instructions: values?.proof_instructions ?? '',
        task_url: values?.task_url ?? '',
        reward: values?.reward ?? '',
        slots: values?.slots ?? '',
        starts_at: isoToLocalInput(values?.starts_at),
        ends_at: isoToLocalInput(values?.ends_at),
        review_days: values?.review_days ?? String(limits.reviewDays.default),
        proof_images_required: values?.proof_images_required ?? '0',
        countries: values?.countries ?? [],
        worker_audience: values?.worker_audience ?? 'everyone',
        min_worker_level: values?.min_worker_level ?? '0',
        daily_limit: values?.daily_limit ?? '',
    });
    const generalError = (errors as Record<string, string | undefined>).campaign;
    const cost = campaignCostPreview(data.reward, data.slots, limits.platformFee);
    const feeOn = limits.platformFee.basisPoints > 0;

    transform((form) => ({ ...form, starts_at: localInputToIso(form.starts_at), ends_at: localInputToIso(form.ends_at) }));

    function handleSubmit(event: FormEvent) {
        event.preventDefault();

        if (isEdit) {
            patch(`/advertise/campaigns/${campaign.id}`, { preserveScroll: true });
        } else {
            post('/advertise/campaigns', { preserveScroll: true });
        }
    }

    function toggleCountry(code: string) {
        setData('countries', data.countries.includes(code) ? data.countries.filter((c) => c !== code) : [...data.countries, code]);
    }

    return (
        <>
            <Head title={isEdit ? 'Edit campaign' : 'Create campaign'} />

            <div className="max-w-2xl space-y-6">
                <Link href="/advertise/campaigns" className="text-body-sm focus-ring rounded-sm text-brand-700">
                    &larr; My campaigns
                </Link>

                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">{isEdit ? 'Edit campaign' : 'Create campaign'}</h1>
                    <p className="text-body text-neutral-600">
                        Your campaign is saved as a draft. When you send it for review, we check it and reserve the budget from your advertising
                        balance.
                    </p>
                </div>

                {campaign?.reviewNote && (
                    <p className="text-body-sm rounded-md border border-warning-border bg-warning-bg px-4 py-3 text-warning-text" role="status">
                        Our team sent this back: {campaign.reviewNote}
                    </p>
                )}

                {generalError && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {generalError}
                    </p>
                )}

                <form onSubmit={handleSubmit} className="space-y-5 rounded-lg border border-neutral-200 bg-white p-6">
                    <div>
                        <label htmlFor="title" className="text-label block text-neutral-700">
                            Title
                        </label>
                        <input
                            id="title"
                            required
                            maxLength={120}
                            value={data.title}
                            onChange={(e) => setData('title', e.target.value)}
                            className={inputClass}
                        />
                        {errors.title && <p className="text-body-sm mt-1.5 text-danger-text">{errors.title}</p>}
                    </div>

                    <div>
                        <label htmlFor="instructions" className="text-label block text-neutral-700">
                            What should workers do?
                        </label>
                        <textarea
                            id="instructions"
                            required
                            maxLength={5000}
                            rows={5}
                            value={data.instructions}
                            onChange={(e) => setData('instructions', e.target.value)}
                            className={inputClass}
                        />
                        {errors.instructions && <p className="text-body-sm mt-1.5 text-danger-text">{errors.instructions}</p>}
                    </div>

                    <div>
                        <label htmlFor="proof_instructions" className="text-label block text-neutral-700">
                            What proof should they send?
                        </label>
                        <textarea
                            id="proof_instructions"
                            required
                            maxLength={2000}
                            rows={3}
                            value={data.proof_instructions}
                            onChange={(e) => setData('proof_instructions', e.target.value)}
                            className={inputClass}
                        />
                        {errors.proof_instructions && <p className="text-body-sm mt-1.5 text-danger-text">{errors.proof_instructions}</p>}
                    </div>

                    <div>
                        <label htmlFor="task_url" className="text-label block text-neutral-700">
                            Task link (optional)
                        </label>
                        <input
                            id="task_url"
                            type="url"
                            value={data.task_url}
                            onChange={(e) => setData('task_url', e.target.value)}
                            className={inputClass}
                        />
                        {errors.task_url && <p className="text-body-sm mt-1.5 text-danger-text">{errors.task_url}</p>}
                    </div>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label htmlFor="reward" className="text-label block text-neutral-700">
                                Reward per task (USD)
                            </label>
                            <input
                                id="reward"
                                required
                                inputMode="decimal"
                                value={data.reward}
                                onChange={(e) => setData('reward', e.target.value)}
                                aria-describedby="reward-hint"
                                className={inputClass}
                            />
                            <p id="reward-hint" className="text-caption mt-1.5 text-neutral-500">
                                Between {limits.minReward} and {limits.maxReward} USD.
                            </p>
                            {errors.reward && <p className="text-body-sm mt-1.5 text-danger-text">{errors.reward}</p>}
                        </div>
                        <div>
                            <label htmlFor="slots" className="text-label block text-neutral-700">
                                Number of workers
                            </label>
                            <input
                                id="slots"
                                required
                                type="number"
                                min={1}
                                max={limits.maxSlots}
                                value={data.slots}
                                onChange={(e) => setData('slots', e.target.value)}
                                className={inputClass}
                            />
                            {errors.slots && <p className="text-body-sm mt-1.5 text-danger-text">{errors.slots}</p>}
                        </div>
                    </div>

                    {cost && (
                        <div className="text-body-sm space-y-1 text-neutral-700" data-testid="cost-preview">
                            {feeOn && limits.platformFee.mode === 'on_top' && (
                                <p>
                                    Ellipzo fee: {cost.feeEach} USD per approved task ({limits.platformFee.percent}%), on top of the reward. Workers
                                    get the full {cost.workerEach} USD.
                                </p>
                            )}
                            {feeOn && limits.platformFee.mode === 'from_reward' && (
                                <p>
                                    Ellipzo fee: {cost.feeEach} USD per approved task ({limits.platformFee.percent}%), taken from the reward. Workers
                                    get {cost.workerEach} USD.
                                </p>
                            )}
                            <p>
                                Total budget: {cost.total} USD{feeOn ? ', fees included' : ''}. You only pay for approved tasks, and anything unused
                                comes back to your balance.
                            </p>
                        </div>
                    )}

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label htmlFor="starts_at" className="text-label block text-neutral-700">
                                Start (optional)
                            </label>
                            <input
                                id="starts_at"
                                type="datetime-local"
                                value={data.starts_at}
                                onChange={(e) => setData('starts_at', e.target.value)}
                                className={inputClass}
                            />
                            {errors.starts_at && <p className="text-body-sm mt-1.5 text-danger-text">{errors.starts_at}</p>}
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
                            {errors.ends_at && <p className="text-body-sm mt-1.5 text-danger-text">{errors.ends_at}</p>}
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label htmlFor="review_days" className="text-label block text-neutral-700">
                                Days to review each proof
                            </label>
                            <input
                                id="review_days"
                                required
                                type="number"
                                min={limits.reviewDays.min}
                                max={limits.reviewDays.max}
                                value={data.review_days}
                                onChange={(e) => setData('review_days', e.target.value)}
                                aria-describedby="review-days-hint"
                                className={inputClass}
                            />
                            <p id="review-days-hint" className="text-caption mt-1.5 text-neutral-500">
                                Proof you don&apos;t review in time is approved and paid automatically. Between {limits.reviewDays.min} and{' '}
                                {limits.reviewDays.max} days.
                            </p>
                            {errors.review_days && <p className="text-body-sm mt-1.5 text-danger-text">{errors.review_days}</p>}
                        </div>
                        <div>
                            <label htmlFor="proof_images_required" className="text-label block text-neutral-700">
                                Screenshots required
                            </label>
                            <input
                                id="proof_images_required"
                                required
                                type="number"
                                min={0}
                                max={limits.maxProofImages}
                                value={data.proof_images_required}
                                onChange={(e) => setData('proof_images_required', e.target.value)}
                                aria-describedby="proof-images-hint"
                                className={inputClass}
                            />
                            <p id="proof-images-hint" className="text-caption mt-1.5 text-neutral-500">
                                How many screenshots each worker must upload (0 to {limits.maxProofImages}). Only you and our team can see them.
                            </p>
                            {errors.proof_images_required && <p className="text-body-sm mt-1.5 text-danger-text">{errors.proof_images_required}</p>}
                        </div>
                    </div>

                    <fieldset>
                        <legend className="text-label text-neutral-700">Countries</legend>
                        <p className="text-caption mt-1 text-neutral-500">Leave all unticked to show the task in every country we support.</p>
                        {countryOptions.length === 0 ? (
                            <p className="text-body-sm mt-2 text-neutral-500">No countries are open for tasks yet.</p>
                        ) : (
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
                        )}
                        {errors.countries && <p className="text-body-sm mt-1.5 text-danger-text">{errors.countries}</p>}
                    </fieldset>

                    <WorkerAudienceFields
                        audience={data.worker_audience}
                        minLevel={data.min_worker_level}
                        levels={limits.levels ?? []}
                        onAudienceChange={(value) => setData('worker_audience', value)}
                        onMinLevelChange={(value) => setData('min_worker_level', value)}
                        dailyLimit={data.daily_limit}
                        onDailyLimitChange={(value) => setData('daily_limit', value)}
                        errors={errors}
                    />

                    <Button type="submit" isLoading={processing}>
                        {isEdit ? 'Save changes' : 'Save draft'}
                    </Button>
                </form>
            </div>
        </>
    );
}

CampaignForm.layout = (page: ReactElement) => <AppLayout pageTitle="Campaign">{page as ReactNode}</AppLayout>;
