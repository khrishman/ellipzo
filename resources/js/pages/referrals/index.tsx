import { Head } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactElement, ReactNode } from 'react';

import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { formatDate, formatMoney } from '@/lib/format';
import type { MoneyAmount } from '@/types/campaigns';

interface ReferralItem {
    id: string;
    name: string;
    joinedAt: string;
    commissionPercent: string;
    commissionEndsAt: string | null;
    earned: MoneyAmount;
    status: 'earning' | 'ended' | 'disqualified';
    statusLabel: string;
}

interface ReferralsProps {
    enabled: boolean;
    code: string | null;
    link: string | null;
    commissionPercent: string;
    commissionDays: number;
    totals: { joined: number; earning: number; earned: MoneyAmount };
    referrals: ReferralItem[];
}

function lengthLabel(days: number): string {
    if (days <= 0) {
        return 'for as long as they keep earning';
    }

    if (days % 365 === 0) {
        const years = days / 365;
        return years === 1 ? 'for their first year' : `for their first ${years} years`;
    }

    return `for their first ${days} days`;
}

export default function Referrals({ enabled, code, link, commissionPercent, commissionDays, totals, referrals }: ReferralsProps) {
    const [copied, setCopied] = useState(false);

    async function handleCopy() {
        if (!link) {
            return;
        }

        try {
            await navigator.clipboard.writeText(link);
            setCopied(true);
        } catch {
            setCopied(false);
        }
    }

    return (
        <>
            <Head title="Referrals" />

            <div className="space-y-6">
                <div className="space-y-2">
                    <h1 className="text-h1 text-neutral-900">Referrals</h1>
                    <p className="text-body text-neutral-600">
                        Invite friends to Ellipzo. You get {commissionPercent}% of what they earn from approved tasks {lengthLabel(commissionDays)},
                        paid by Ellipzo, so their own reward stays the same.
                    </p>
                </div>

                {enabled && link ? (
                    <section className="max-w-2xl space-y-3 rounded-lg border border-neutral-200 bg-white p-6" aria-labelledby="invite-link-heading">
                        <h2 id="invite-link-heading" className="text-h4 text-neutral-900">
                            Your invite link
                        </h2>
                        <div className="flex flex-wrap items-center gap-2">
                            <input
                                id="invite-link"
                                aria-label="Invite link"
                                readOnly
                                value={link}
                                onFocus={(event) => event.currentTarget.select()}
                                className="text-body-sm min-w-0 flex-1 rounded-md border border-neutral-300 bg-neutral-50 px-3 py-2 text-neutral-900"
                            />
                            <Button type="button" onClick={handleCopy}>
                                {copied ? 'Copied' : 'Copy link'}
                            </Button>
                        </div>
                        <p className="text-caption text-neutral-500">
                            Your code is <span className="font-semibold text-neutral-700">{code}</span>. A friend can also type it at the end of the
                            sign-up address as ?ref={code}.
                        </p>
                    </section>
                ) : (
                    <p className="text-body-sm rounded-md border border-neutral-200 bg-white px-4 py-3 text-neutral-600" role="status">
                        Referrals aren't open on your account right now.
                    </p>
                )}

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3" role="group" aria-label="Referral totals">
                    <div className="rounded-lg border border-neutral-200 bg-white p-4">
                        <p className="text-caption text-neutral-500">Friends joined</p>
                        <p className="text-h4 mt-1 text-neutral-900">{totals.joined}</p>
                    </div>
                    <div className="rounded-lg border border-neutral-200 bg-white p-4">
                        <p className="text-caption text-neutral-500">Friends earning</p>
                        <p className="text-h4 mt-1 text-neutral-900">{totals.earning}</p>
                    </div>
                    <div className="rounded-lg border border-neutral-200 bg-white p-4">
                        <p className="text-caption text-neutral-500">You earned</p>
                        <p className="text-h4 mt-1 text-neutral-900">{formatMoney(totals.earned)}</p>
                    </div>
                </div>

                <section className="space-y-3" aria-labelledby="how-it-works-heading">
                    <h2 id="how-it-works-heading" className="text-h4 text-neutral-900">
                        How it works
                    </h2>
                    <ul className="text-body-sm list-disc space-y-1 pl-5 text-neutral-600">
                        <li>Your friend signs up through your link and starts doing tasks.</li>
                        <li>When one of their task rewards finishes its hold period, your share goes straight into your available balance.</li>
                        <li>You don't earn from tasks on your own campaigns, or from accounts that share your payout number.</li>
                    </ul>
                </section>

                <section className="space-y-3" aria-labelledby="friends-heading">
                    <h2 id="friends-heading" className="text-h4 text-neutral-900">
                        Friends who joined
                    </h2>
                    {referrals.length === 0 ? (
                        <p className="text-body-sm text-neutral-500">Nobody has joined with your link yet.</p>
                    ) : (
                        <ul className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                            {referrals.map((item) => (
                                <li key={item.id} className="flex flex-wrap items-start justify-between gap-3 p-4">
                                    <div className="space-y-1">
                                        <p className="text-body font-medium text-neutral-900">{item.name}</p>
                                        <p className="text-body-sm text-neutral-600">
                                            Joined {formatDate(item.joinedAt)} &middot; you earned {formatMoney(item.earned)}
                                        </p>
                                        {item.status === 'earning' && item.commissionEndsAt && (
                                            <p className="text-caption text-neutral-500">
                                                {item.commissionPercent}% until {formatDate(item.commissionEndsAt)}
                                            </p>
                                        )}
                                    </div>
                                    <StatusPill status={item.status} label={item.statusLabel} />
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}

Referrals.layout = (page: ReactElement) => <AppLayout pageTitle="Referrals">{page as ReactNode}</AppLayout>;
