import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';

interface Category {
    value: string;
    label: string;
    linkType: string | null;
}

interface LinkChoice {
    id: string;
    label: string;
}

interface SupportCreateProps {
    categories: Category[];
    linkChoices: Record<string, LinkChoice[]>;
    selectedCategory: string | null;
    selectedItem: string | null;
    canOpen: boolean;
    blockedReason: string | null;
    maxMessageLength: number;
    maxAttachmentKilobytes: number;
}

const itemLabels: Record<string, string> = {
    submission: 'Which task?',
    withdrawal: 'Which withdrawal?',
    deposit: 'Which deposit?',
    campaign: 'Which campaign?',
};

const inputClass = 'focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900';

export default function SupportCreate({
    categories,
    linkChoices,
    selectedCategory,
    selectedItem,
    canOpen,
    blockedReason,
    maxMessageLength,
    maxAttachmentKilobytes,
}: SupportCreateProps) {
    const { data, setData, post, processing, errors } = useForm<{
        category: string;
        item: string;
        subject: string;
        message: string;
        attachment: File | null;
    }>({
        category: selectedCategory ?? '',
        item: selectedItem ?? '',
        subject: '',
        message: '',
        attachment: null,
    });

    const category = categories.find((c) => c.value === data.category);
    const choices = category?.linkType ? (linkChoices[category.linkType] ?? []) : [];
    const generalError = (errors as Record<string, string | undefined>).support;

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        post('/support', { forceFormData: true });
    }

    function changeCategory(value: string) {
        setData((previous) => ({ ...previous, category: value, item: '' }));
    }

    return (
        <>
            <Head title="New support request" />

            <div className="max-w-2xl space-y-6">
                <div className="space-y-2">
                    <Link href="/support" className="text-body-sm focus-ring rounded-sm text-brand-700 underline">
                        Back to Support
                    </Link>
                    <h1 className="text-h1 text-neutral-900">New support request</h1>
                    <p className="text-body text-neutral-600">
                        Tell us what happened and what you expected. Never share your password or wallet PIN, we will never ask for them.
                    </p>
                </div>

                {generalError && (
                    <p className="text-body-sm rounded-md border border-danger-text px-4 py-3 text-danger-text" role="alert">
                        {generalError}
                    </p>
                )}

                {!canOpen ? (
                    <p className="text-body rounded-lg border border-neutral-200 bg-white p-6 text-neutral-600">{blockedReason}</p>
                ) : (
                    <form onSubmit={handleSubmit} className="space-y-4 rounded-lg border border-neutral-200 bg-white p-6">
                        <div>
                            <label htmlFor="category" className="text-label block text-neutral-700">
                                What is it about?
                            </label>
                            <select
                                id="category"
                                required
                                value={data.category}
                                onChange={(e) => changeCategory(e.target.value)}
                                aria-invalid={errors.category ? 'true' : undefined}
                                className={inputClass}
                            >
                                <option value="" disabled>
                                    Choose one
                                </option>
                                {categories.map((c) => (
                                    <option key={c.value} value={c.value}>
                                        {c.label}
                                    </option>
                                ))}
                            </select>
                            {errors.category && <p className="text-body-sm mt-1.5 text-danger-text">{errors.category}</p>}
                        </div>

                        {category?.linkType && (
                            <div>
                                <label htmlFor="item" className="text-label block text-neutral-700">
                                    {itemLabels[category.linkType] ?? 'Which one?'} (optional)
                                </label>
                                {choices.length === 0 ? (
                                    <p className="text-body-sm mt-1.5 text-neutral-500">You don't have any yet, so you can skip this.</p>
                                ) : (
                                    <select
                                        id="item"
                                        value={data.item}
                                        onChange={(e) => setData('item', e.target.value)}
                                        aria-invalid={errors.item ? 'true' : undefined}
                                        className={inputClass}
                                    >
                                        <option value="">Not about one in particular</option>
                                        {choices.map((choice) => (
                                            <option key={choice.id} value={choice.id}>
                                                {choice.label}
                                            </option>
                                        ))}
                                    </select>
                                )}
                                {errors.item && <p className="text-body-sm mt-1.5 text-danger-text">{errors.item}</p>}
                            </div>
                        )}

                        <div>
                            <label htmlFor="subject" className="text-label block text-neutral-700">
                                Subject
                            </label>
                            <input
                                id="subject"
                                type="text"
                                required
                                maxLength={120}
                                value={data.subject}
                                onChange={(e) => setData('subject', e.target.value)}
                                aria-invalid={errors.subject ? 'true' : undefined}
                                className={inputClass}
                            />
                            {errors.subject && <p className="text-body-sm mt-1.5 text-danger-text">{errors.subject}</p>}
                        </div>

                        <div>
                            <label htmlFor="message" className="text-label block text-neutral-700">
                                Message
                            </label>
                            <textarea
                                id="message"
                                required
                                rows={6}
                                maxLength={maxMessageLength}
                                value={data.message}
                                onChange={(e) => setData('message', e.target.value)}
                                aria-invalid={errors.message ? 'true' : undefined}
                                className={inputClass}
                            />
                            {errors.message && <p className="text-body-sm mt-1.5 text-danger-text">{errors.message}</p>}
                        </div>

                        <div>
                            <label htmlFor="attachment" className="text-label block text-neutral-700">
                                Screenshot (optional)
                            </label>
                            <input
                                id="attachment"
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                onChange={(e) => setData('attachment', e.target.files?.[0] ?? null)}
                                aria-invalid={errors.attachment ? 'true' : undefined}
                                aria-describedby="attachment-hint"
                                className="focus-ring mt-1.5 block w-full text-sm text-neutral-700"
                            />
                            <p id="attachment-hint" className="text-caption mt-1.5 text-neutral-500">
                                JPG, PNG or WebP, up to {Math.round(maxAttachmentKilobytes / 1024)} MB. Only you and our support team can see it.
                            </p>
                            {errors.attachment && <p className="text-body-sm mt-1.5 text-danger-text">{errors.attachment}</p>}
                        </div>

                        <Button type="submit" isLoading={processing}>
                            Send request
                        </Button>
                    </form>
                )}
            </div>
        </>
    );
}

SupportCreate.layout = (page: ReactElement) => <AppLayout pageTitle="Support">{page as ReactNode}</AppLayout>;
