import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AdminLayout from '@/layouts/admin-layout';
import { formatDate, localInputToIso } from '@/lib/format';

interface NoticeItem {
    id: number;
    message: string;
    tone: 'info' | 'warning';
    startsAt: string;
    endsAt: string | null;
    isLive: boolean;
    isUpcoming: boolean;
}

interface NoticeForm {
    message: string;
    tone: 'info' | 'warning';
    starts_at: string;
    ends_at: string;
}

const inputClass = 'focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900';

function statusLabel(notice: NoticeItem): string {
    if (notice.isLive) {
        return 'Showing now';
    }

    return notice.isUpcoming ? 'Scheduled' : 'Ended';
}

export default function AdminNotices({ notices }: { notices: NoticeItem[] }) {
    const { data, setData, post, processing, errors, reset, transform } = useForm<NoticeForm>({
        message: '',
        tone: 'info',
        starts_at: '',
        ends_at: '',
    });
    const [ending, setEnding] = useState<number | null>(null);

    transform((form) => ({ ...form, starts_at: localInputToIso(form.starts_at), ends_at: localInputToIso(form.ends_at) }));

    function handleSubmit(event: FormEvent) {
        event.preventDefault();
        post('/admin/notices', { preserveScroll: true, onSuccess: () => reset() });
    }

    function end(notice: NoticeItem) {
        if (!window.confirm('Stop showing this notice?')) {
            return;
        }

        setEnding(notice.id);
        router.post(`/admin/notices/${notice.id}/end`, {}, { preserveScroll: true, onFinish: () => setEnding(null) });
    }

    return (
        <>
            <Head title="Notices" />

            <div className="max-w-3xl space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Site notices</h1>
                    <p className="text-body text-neutral-600">
                        A notice shows as a banner at the top of every signed-in page until it ends or the user closes it. Only the newest one shows.
                        Nothing is emailed.
                    </p>
                </div>

                <form onSubmit={handleSubmit} className="space-y-4 rounded-lg border border-neutral-200 bg-white p-6">
                    <div>
                        <label htmlFor="notice-message" className="text-label block text-neutral-700">
                            Message
                        </label>
                        <textarea
                            id="notice-message"
                            required
                            minLength={3}
                            maxLength={500}
                            rows={3}
                            value={data.message}
                            onChange={(e) => setData('message', e.target.value)}
                            className={inputClass}
                        />
                        {errors.message && <p className="text-body-sm mt-1.5 text-danger-text">{errors.message}</p>}
                    </div>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <label htmlFor="notice-tone" className="text-label block text-neutral-700">
                                Style
                            </label>
                            <select
                                id="notice-tone"
                                value={data.tone}
                                onChange={(e) => setData('tone', e.target.value as NoticeForm['tone'])}
                                className={inputClass}
                            >
                                <option value="info">Information</option>
                                <option value="warning">Warning</option>
                            </select>
                        </div>
                        <div>
                            <label htmlFor="notice-start" className="text-label block text-neutral-700">
                                Start (optional)
                            </label>
                            <input
                                id="notice-start"
                                type="datetime-local"
                                value={data.starts_at}
                                onChange={(e) => setData('starts_at', e.target.value)}
                                className={inputClass}
                            />
                        </div>
                        <div>
                            <label htmlFor="notice-end" className="text-label block text-neutral-700">
                                End (optional)
                            </label>
                            <input
                                id="notice-end"
                                type="datetime-local"
                                value={data.ends_at}
                                onChange={(e) => setData('ends_at', e.target.value)}
                                className={inputClass}
                            />
                            {errors.ends_at && <p className="text-body-sm mt-1.5 text-danger-text">{errors.ends_at}</p>}
                        </div>
                    </div>
                    <Button type="submit" isLoading={processing}>
                        Post notice
                    </Button>
                </form>

                {notices.length === 0 ? (
                    <p className="text-body-sm text-neutral-500">No notices yet.</p>
                ) : (
                    <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                        {notices.map((notice) => (
                            <li key={notice.id} className="flex flex-wrap items-start justify-between gap-3 p-4">
                                <div className="space-y-1">
                                    <p className="text-body-sm whitespace-pre-line text-neutral-900">{notice.message}</p>
                                    <p className="text-caption text-neutral-500">
                                        {statusLabel(notice)} &middot; {notice.tone === 'warning' ? 'Warning' : 'Information'} &middot; from{' '}
                                        {formatDate(notice.startsAt)}
                                        {notice.endsAt ? ` to ${formatDate(notice.endsAt)}` : ''}
                                    </p>
                                </div>
                                {(notice.isLive || notice.isUpcoming) && (
                                    <Button size="sm" variant="ghost" isLoading={ending === notice.id} onClick={() => end(notice)}>
                                        End now
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

AdminNotices.layout = (page: ReactElement) => <AdminLayout pageTitle="Notices">{page as ReactNode}</AdminLayout>;
