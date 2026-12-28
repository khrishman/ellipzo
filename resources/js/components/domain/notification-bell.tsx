import { Link, usePage } from '@inertiajs/react';
import { Bell } from 'lucide-react';

import { cn } from '@/lib/utils';

interface NotificationBellProps {
    className?: string;
}

/** Links to the Notifications page and shows how many notices are unread. */
export function NotificationBell({ className }: NotificationBellProps) {
    const { props, url } = usePage();
    const unread = props.notifications?.unread ?? 0;
    const label = unread > 0 ? `Notifications, ${unread} unread` : 'Notifications';
    const badge = unread > 99 ? '99+' : String(unread);

    return (
        <Link
            href="/notifications"
            aria-label={label}
            aria-current={url === '/notifications' || url.startsWith('/notifications?') ? 'page' : undefined}
            className={cn(
                'focus-ring relative inline-flex size-10 items-center justify-center rounded-md text-neutral-600 hover:bg-neutral-100',
                className,
            )}
        >
            <Bell className="size-5" aria-hidden="true" />
            {unread > 0 && (
                <span
                    aria-hidden="true"
                    className="absolute top-1 right-1 min-w-4 rounded-full bg-danger-text px-1 text-center text-[10px] leading-4 font-semibold text-white"
                >
                    {badge}
                </span>
            )}
        </Link>
    );
}
