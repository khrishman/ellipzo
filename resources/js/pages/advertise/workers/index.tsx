import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate } from '@/lib/format';
import { levelRuleText, workerStatsText } from '@/lib/workers';
import type { WorkerLevelRule, WorkerListType, WorkerStatsSummary } from '@/types/campaigns';

interface WorkerEntry {
    id: number;
    list: WorkerListType;
    username: string | null;
    stats: WorkerStatsSummary | null;
    addedAt: string | null;
}

interface WorkersProps {
    entries: WorkerEntry[];
    levels: WorkerLevelRule[];
}

function WorkerList({ title, description, entries, empty }: { title: string; description: string; entries: WorkerEntry[]; empty: string }) {
    const [busy, setBusy] = useState<number | null>(null);

    function remove(entry: WorkerEntry) {
        setBusy(entry.id);
        router.delete(`/advertise/workers/${entry.id}`, { preserveScroll: true, onFinish: () => setBusy(null) });
    }

    return (
        <section className="space-y-3" aria-label={title}>
            <div>
                <h2 className="text-h4 text-neutral-900">{title}</h2>
                <p className="text-body-sm text-neutral-600">{description}</p>
            </div>
            {entries.length === 0 ? (
                <p className="text-body-sm text-neutral-500">{empty}</p>
            ) : (
                <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                    {entries.map((entry) => (
                        <li key={entry.id} className="flex flex-wrap items-center justify-between gap-3 p-4">
                            <div className="space-y-1">
                                <p className="text-body font-medium text-neutral-900">{entry.username ? `@${entry.username}` : 'A worker'}</p>
                                <p className="text-caption text-neutral-500">
                                    {entry.stats ? workerStatsText(entry.stats) : ''} &middot; added {formatDate(entry.addedAt)}
                                </p>
                            </div>
                            <Button size="sm" variant="ghost" isLoading={busy === entry.id} onClick={() => remove(entry)}>
                                Remove
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

export default function Workers({ entries, levels }: WorkersProps) {
    const favourites = entries.filter((e) => e.list === 'favourite');
    const blocked = entries.filter((e) => e.list === 'blocked');

    return (
        <>
            <Head title="My workers" />

            <div className="space-y-8">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">My workers</h1>
                    <p className="text-body text-neutral-600">
                        Add workers from their proof on the review page. Favourites can do campaigns you limit to favourites. Blocked workers can’t
                        see any of your tasks.
                    </p>
                </div>

                <WorkerList
                    title="Favourites"
                    description="Workers you trust. Limit a campaign to them under “Who can do this task”."
                    entries={favourites}
                    empty="No favourites yet."
                />
                <WorkerList
                    title="Blocked"
                    description="They keep any rewards already approved. Proof they sent before you blocked them still needs your review."
                    entries={blocked}
                    empty="You haven’t blocked anyone."
                />

                {levels.length > 0 && (
                    <section className="space-y-2 rounded-lg border border-neutral-200 bg-white p-6">
                        <h2 className="text-h4 text-neutral-900">Worker levels</h2>
                        <p className="text-body-sm text-neutral-600">
                            Every worker starts at level 0 and moves up as their tasks are approved. You can set a minimum level on a campaign.
                        </p>
                        <ul className="text-body-sm list-disc space-y-1 pl-5 text-neutral-700">
                            {levels.map((rule) => (
                                <li key={rule.level}>{levelRuleText(rule)}</li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </>
    );
}

Workers.layout = (page: ReactElement) => <AppLayout pageTitle="My workers">{page as ReactNode}</AppLayout>;
