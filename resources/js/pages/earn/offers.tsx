import { Head } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate } from '@/lib/format';

interface MoneyAmount {
    atomic: string;
    formatted: string;
    currency: string;
}

interface Offerwall {
    key: string;
    label: string;
    url: string | null;
}

interface Conversion {
    id: string;
    offerName: string | null;
    reward: MoneyAmount;
    status: 'held' | 'available' | 'reversed' | 'reversed_late' | 'rejected';
    statusLabel: string;
    maturesAt: string | null;
    createdAt: string | null;
}

interface OffersProps {
    blockedReason: string | null;
    offerwalls: Offerwall[];
    holdDays: number;
    conversions: Conversion[];
}

export default function Offers({ blockedReason, offerwalls, holdDays, conversions }: OffersProps) {
    const [selected, setSelected] = useState(offerwalls[0]?.key ?? null);
    const wall = offerwalls.find((item) => item.key === selected) ?? null;

    return (
        <>
            <Head title="Offers and surveys" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Offers and surveys</h1>
                    <p className="text-body text-neutral-600">
                        Finish a survey or an offer from one of our partners and we add your reward to your balance. Rewards stay on hold for{' '}
                        {holdDays} days before you can withdraw them, in case the partner reverses the offer.
                    </p>
                </div>

                {blockedReason ? (
                    <p className="text-body max-w-lg rounded-lg border border-neutral-200 bg-white p-6 text-neutral-600">{blockedReason}</p>
                ) : (
                    <>
                        {offerwalls.length > 1 && (
                            <div className="flex flex-wrap gap-2" role="group" aria-label="Choose a partner">
                                {offerwalls.map((item) => (
                                    <Button
                                        key={item.key}
                                        size="sm"
                                        variant={item.key === selected ? 'primary' : 'secondary'}
                                        onClick={() => setSelected(item.key)}
                                    >
                                        {item.label}
                                    </Button>
                                ))}
                            </div>
                        )}
                        {wall?.url && (
                            <iframe
                                title={wall.label}
                                src={wall.url}
                                className="h-[75vh] w-full rounded-lg border border-neutral-200 bg-white"
                                sandbox="allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox allow-forms"
                                referrerPolicy="no-referrer"
                            />
                        )}
                    </>
                )}

                {conversions.length > 0 && (
                    <section className="space-y-3" aria-label="Your offer rewards">
                        <h2 className="text-h3 text-neutral-900">Your offer rewards</h2>
                        <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                            {conversions.map((item) => (
                                <li key={item.id} className="flex flex-wrap items-center justify-between gap-3 p-4">
                                    <div className="space-y-1">
                                        <p className="text-body font-medium text-neutral-900">{item.offerName ?? 'Offer'}</p>
                                        <p className="text-body-sm text-neutral-600">
                                            {item.statusLabel}
                                            {item.status === 'held' && item.maturesAt && <> &middot; available {formatDate(item.maturesAt)}</>}
                                        </p>
                                    </div>
                                    <span className="text-body font-semibold text-neutral-900">
                                        {item.reward.formatted} {item.reward.currency}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </>
    );
}

Offers.layout = (page: ReactElement) => <AppLayout pageTitle="Offers and surveys">{page as ReactNode}</AppLayout>;
