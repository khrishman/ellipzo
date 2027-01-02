import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';

import { Button } from '@/components/ui/button';

interface BulkReviewBarProps {
    /** e.g. /advertise/submissions/bulk or /admin/submissions/bulk */
    action: string;
    selected: string[];
    allIds: string[];
    onSelectionChange: (ids: string[]) => void;
}

/** Select-all plus "Approve selected" / "Reject selected" for pending proof. */
export function BulkReviewBar({ action, selected, allIds, onSelectionChange }: BulkReviewBarProps) {
    const { bulkResult } = usePage<{ bulkResult?: { done: number; skipped: number } | null }>().props;
    const [rejecting, setRejecting] = useState(false);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState<'approve' | 'reject' | null>(null);
    const [error, setError] = useState<string | null>(null);
    const allSelected = allIds.length > 0 && selected.length === allIds.length;

    function send(kind: 'approve' | 'reject', event?: FormEvent) {
        event?.preventDefault();

        if (kind === 'approve' && !window.confirm(`Approve ${selected.length} submissions? Each worker is paid from the campaign budget.`)) {
            return;
        }

        setBusy(kind);
        setError(null);
        router.post(
            action,
            { ids: selected, action: kind, reason: kind === 'reject' ? reason : null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    onSelectionChange([]);
                    setRejecting(false);
                    setReason('');
                },
                onError: (errors) => setError(errors.reason ?? errors.ids ?? 'That did not work. Try again.'),
                onFinish: () => setBusy(null),
            },
        );
    }

    if (allIds.length === 0 && !bulkResult) {
        return null;
    }

    return (
        <div className="space-y-3 rounded-lg border border-neutral-200 bg-white p-4" data-testid="bulk-review">
            {bulkResult && (
                <p className="text-body-sm text-success-700" role="status">
                    {bulkResult.done} done{bulkResult.skipped > 0 ? `, ${bulkResult.skipped} skipped because they had already moved on` : ''}.
                </p>
            )}
            {allIds.length > 0 && (
                <div className="flex flex-wrap items-center gap-3">
                    <label className="text-body-sm flex items-center gap-2 text-neutral-700">
                        <input type="checkbox" checked={allSelected} onChange={() => onSelectionChange(allSelected ? [] : allIds)} />
                        Select all waiting ({allIds.length})
                    </label>
                    {selected.length > 0 && !rejecting && (
                        <>
                            <Button size="sm" variant="success" isLoading={busy === 'approve'} onClick={() => send('approve')}>
                                Approve {selected.length}
                            </Button>
                            <Button size="sm" variant="secondary" onClick={() => setRejecting(true)}>
                                Reject {selected.length}
                            </Button>
                        </>
                    )}
                </div>
            )}
            {rejecting && selected.length > 0 && (
                <form onSubmit={(e) => send('reject', e)} className="space-y-2">
                    <label htmlFor="bulk-reason" className="text-label block text-neutral-700">
                        Why are you rejecting them? Every worker in this batch will see this.
                    </label>
                    <textarea
                        id="bulk-reason"
                        required
                        minLength={3}
                        maxLength={1000}
                        rows={2}
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        className="focus-ring block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                    />
                    <div className="flex gap-2">
                        <Button size="sm" variant="danger" type="submit" isLoading={busy === 'reject'}>
                            Reject {selected.length}
                        </Button>
                        <Button size="sm" variant="ghost" type="button" onClick={() => setRejecting(false)}>
                            Cancel
                        </Button>
                    </div>
                </form>
            )}
            {error && (
                <p className="text-body-sm text-danger-text" role="alert">
                    {error}
                </p>
            )}
        </div>
    );
}
