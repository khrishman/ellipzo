import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import PublicLayout from '@/layouts/public-layout';
import { payoutRegion } from '@/lib/payout-regions';
import type { PublicEarnFacts } from '@/types/public';

type HowItWorksProps = PublicEarnFacts;

interface Side {
    title: string;
    steps: string[];
    link: { href: string; label: string };
}

export default function HowItWorks({ holdDays, newAccountHoldDays, newAccountAgeDays, reviewDays, payoutMethods }: HowItWorksProps) {
    const methodNames = payoutMethods.map((method) => `${method.label} (${payoutRegion(method)})`);

    const sides: Side[] = [
        {
            title: 'If you want to earn',
            steps: [
                'Create a free account and add your country and date of birth.',
                'Open Tasks and pick one that is open in your country.',
                'Do the task and send the proof it asks for: a note, a link and screenshots if needed.',
                'Once your proof is approved, the reward is added to your balance in US dollars.',
                `After the hold period, withdraw it${methodNames.length > 0 ? ` to ${methodNames.join(', ')}` : ''}.`,
            ],
            link: { href: '/earn', label: 'More about earning' },
        },
        {
            title: 'If you want to advertise',
            steps: [
                'Add funds to your advertising balance.',
                'Create a campaign: the task, the proof you need, the reward per task and how many people can do it.',
                'Our team checks the campaign, then its budget is set aside and it goes live.',
                `Review each proof: approve it, reject it with a reason, or send it back once to be fixed. You have ${reviewDays} days by default.`,
                'When the campaign ends, any budget that was not used goes back to your balance.',
            ],
            link: { href: '/advertise', label: 'More about advertising' },
        },
    ];

    const rules = [
        {
            title: 'Reviews have a deadline',
            text: `Every proof has a review deadline set by the advertiser (${reviewDays} days unless they choose otherwise). If nobody reviews it by then, it is approved and paid automatically, so workers are never left waiting.`,
        },
        {
            title: 'One chance to fix a proof',
            text: 'An advertiser can send a proof back once with a note saying what to change. The worker keeps their place and has a few days to send new proof. If they don’t, the proof is rejected and the slot opens again.',
        },
        {
            title: 'Rewards are held first',
            text: `Approved rewards are held for ${holdDays} days (${newAccountHoldDays} days for accounts under ${newAccountAgeDays} days old) before they can be withdrawn. This gives time to catch fake work.`,
        },
        {
            title: 'Fair play',
            text: 'Each person can do each task once, advertisers can’t do their own tasks, and payouts to a wallet shared by several accounts are checked by our team before they are paid.',
        },
    ];

    return (
        <>
            <Head title="How It Works" />
            <div className="mx-auto max-w-[960px] space-y-12 px-4 py-16 sm:px-6 lg:px-8">
                <div className="space-y-4 text-center">
                    <h1 className="text-h1 text-neutral-900">How Ellipzo works</h1>
                    <p className="text-body-lg mx-auto max-w-2xl text-neutral-600">
                        Advertisers pay for small, real tasks. People do those tasks, send proof and get paid for the work that is approved.
                    </p>
                </div>

                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                    {sides.map((side) => (
                        <section key={side.title} className="space-y-3 rounded-lg border border-neutral-200 bg-white p-6">
                            <h2 className="text-h4 text-neutral-900">{side.title}</h2>
                            <ol className="text-body-sm list-decimal space-y-2 pl-5 text-neutral-600">
                                {side.steps.map((step) => (
                                    <li key={step}>{step}</li>
                                ))}
                            </ol>
                            <Link href={side.link.href} className="text-body-sm focus-ring inline-block rounded-sm text-brand-700 underline">
                                {side.link.label}
                            </Link>
                        </section>
                    ))}
                </div>

                <section className="space-y-4" aria-labelledby="rules-heading">
                    <h2 id="rules-heading" className="text-h3 text-neutral-900">
                        The rules that keep it fair
                    </h2>
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        {rules.map((rule) => (
                            <div key={rule.title} className="rounded-lg border border-neutral-200 bg-white p-6">
                                <h3 className="text-label text-neutral-900">{rule.title}</h3>
                                <p className="text-body-sm mt-2 text-neutral-600">{rule.text}</p>
                            </div>
                        ))}
                    </div>
                </section>

                <div className="flex flex-col items-center gap-3 text-center">
                    <p className="text-body-sm text-neutral-500">Ellipzo is not an investment platform. Earnings come only from approved work.</p>
                    <div className="flex flex-col gap-3 sm:flex-row">
                        <Button asChild size="lg">
                            <Link href="/register">Create an account</Link>
                        </Button>
                        <Button asChild variant="secondary" size="lg">
                            <Link href="/help">Read the help page</Link>
                        </Button>
                    </div>
                </div>
            </div>
        </>
    );
}

HowItWorks.layout = (page: ReactElement) => <PublicLayout>{page as ReactNode}</PublicLayout>;
