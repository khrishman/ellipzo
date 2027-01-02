import { cn } from '@/lib/utils';

const tones: Record<string, string> = {
    draft: 'bg-neutral-100 text-neutral-700',
    pending_review: 'bg-warning-bg text-warning-text',
    pending: 'bg-warning-bg text-warning-text',
    active: 'bg-status-success-bg text-status-success-text',
    approved: 'bg-status-success-bg text-status-success-text',
    paused: 'bg-neutral-100 text-neutral-700',
    finished: 'bg-brand-50 text-brand-700',
    rejected: 'bg-danger-bg text-danger-text',
    revision_requested: 'bg-warning-bg text-warning-text',
    earning: 'bg-status-success-bg text-status-success-text',
    ended: 'bg-neutral-100 text-neutral-700',
    disqualified: 'bg-danger-bg text-danger-text',
};

export function StatusPill({ status, label }: { status: string; label: string }) {
    return <span className={cn('text-caption inline-flex rounded-full px-2 py-0.5 font-medium', tones[status] ?? tones.draft)}>{label}</span>;
}
