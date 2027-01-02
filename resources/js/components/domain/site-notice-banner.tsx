import { usePage } from '@inertiajs/react';
import { useState } from 'react';

import { cn } from '@/lib/utils';

interface SiteNotice {
    id: number;
    message: string;
    tone: 'info' | 'warning';
}

const storageKey = (id: number) => `ellipzo.notice.${id}.dismissed`;

function wasDismissed(id: number): boolean {
    try {
        return window.localStorage.getItem(storageKey(id)) === '1';
    } catch {
        return false;
    }
}

/** The site-wide notice staff posted, until the user closes it. */
export function SiteNoticeBanner() {
    const { siteNotice } = usePage<{ siteNotice?: SiteNotice | null }>().props;
    const [dismissedId, setDismissedId] = useState<number | null>(null);

    if (!siteNotice || dismissedId === siteNotice.id || wasDismissed(siteNotice.id)) {
        return null;
    }

    function dismiss() {
        if (!siteNotice) {
            return;
        }

        try {
            window.localStorage.setItem(storageKey(siteNotice.id), '1');
        } catch {
            // Private browsing: it just comes back on the next page.
        }

        setDismissedId(siteNotice.id);
    }

    return (
        <div
            role="status"
            className={cn(
                'text-body-sm flex items-start gap-3 border-b px-4 py-2 sm:px-6 lg:px-8',
                siteNotice.tone === 'warning'
                    ? 'border-warning-border bg-warning-bg text-warning-text'
                    : 'border-brand-200 bg-brand-50 text-brand-700',
            )}
        >
            <p className="flex-1 whitespace-pre-line">{siteNotice.message}</p>
            <button type="button" onClick={dismiss} className="focus-ring rounded-sm font-medium underline">
                Close
            </button>
        </div>
    );
}
