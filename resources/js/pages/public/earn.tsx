import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import PublicLayout from '@/layouts/public-layout';
import { payoutFee, payoutRegion } from '@/lib/payout-regions';
import type { PublicEarnFacts } from '@/types/public';

type EarnProps = PublicEarnFacts;

function steps(facts: EarnProps): { title: string; text: string }[] {
    return [
        {
            title: 'Pick a task',
            text: 'Advertisers post small tasks, like following a page, signing up for an app or giving quick feedback. Each one shows the reward, what to do and what proof to send.',
        },
        {
            title: 'Send your proof',
            text: 'Do the task, then send the proof it asks for: a short note, a link, and screenshots when the advertiser needs them. You can do each task once.',
        },
        {
            title: 'Get approved',
            text: `The advertiser checks your proof. If they don't review it within the time set on the task (usually ${facts.reviewDays} days), it is approved automatically. They can also ask you once to fix something instead of rejecting it.`,
        },
        {
            title: 'Withdraw',
            text: `An approved reward is held for ${facts.holdDays} days, then you can withdraw it. The minimum withdrawal is $${facts.minimumWithdrawal.formatted}.`,
        },
    ];
}

export default function Earn(props: EarnProps) {
    const { holdDays, newAccountHoldDays, newAccountAgeDays, referralPercent, payoutMethods } = props;

    return (
        <>
            <Head title="Earn" />
            <div className="mx-auto max-w-[960px] space-y-12 px-4 py-16 sm:px-6 lg:px-8">
                <div className="space-y-4 text-center">
                    <h1 className="text-h1 text-neutral-900">Earn money by doing small online tasks</h1>
                    <p className="text-body-lg mx-auto max-w-2xl text-neutral-600">
                        Pick a task, do it, send proof. When it is approved, the reward goes to your Ellipzo balance in US dollars, and you can
                        withdraw it to a local wallet or a crypto wallet.
                    </p>
                    <div className="flex flex-col justify-center gap-3 sm:flex-row">
                        <Button asChild size="lg">
                            <Link href="/register">Create an account</Link>
                        </Button>
                        <Button asChild variant="secondary" size="lg">
                            <Link href="/login">Sign in</Link>
                        </Button>
                    </div>
                </div>

                <ol className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    {steps(props).map((step, index) => (
                        <li key={step.title} className="rounded-lg border border-neutral-200 bg-white p-6">
                            <p className="text-caption font-semibold text-brand-700">Step {index + 1}</p>
                            <h2 className="text-h4 mt-1 text-neutral-900">{step.title}</h2>
                            <p className="text-body-sm mt-2 text-neutral-600">{step.text}</p>
                        </li>
                    ))}
                </ol>

                <section className="space-y-3 rounded-lg border border-neutral-200 bg-white p-6" aria-labelledby="payouts-heading">
                    <h2 id="payouts-heading" className="text-h4 text-neutral-900">
                        How you get paid
                    </h2>
                    <p className="text-body-sm text-neutral-600">
                        Rewards are counted in US dollars. Each approved reward is held for {holdDays} days ({newAccountHoldDays} days while your
                        account is less than {newAccountAgeDays} days old), which protects advertisers from fake work. After that it is in your
                        available balance and you can withdraw it. Our team sends every payout and lets you know when it is paid.
                    </p>

                    {payoutMethods.length > 0 ? (
                        <div className="overflow-x-auto">
                            <table className="text-body-sm w-full text-left">
                                <thead>
                                    <tr className="border-b border-neutral-200 text-neutral-500">
                                        <th scope="col" className="py-2 pr-4 font-medium">
                                            Method
                                        </th>
                                        <th scope="col" className="py-2 pr-4 font-medium">
                                            Where
                                        </th>
                                        <th scope="col" className="py-2 pr-4 font-medium">
                                            Minimum
                                        </th>
                                        <th scope="col" className="py-2 font-medium">
                                            Fee
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {payoutMethods.map((method) => (
                                        <tr key={method.label} className="border-b border-neutral-100 text-neutral-900 last:border-0">
                                            <td className="py-2 pr-4">{method.label}</td>
                                            <td className="py-2 pr-4">{payoutRegion(method)}</td>
                                            <td className="py-2 pr-4">${method.minimum.formatted}</td>
                                            <td className="py-2">{payoutFee(method)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <p className="text-body-sm text-neutral-600">Payout methods are being set up. You can still earn and keep your balance.</p>
                    )}
                </section>

                {referralPercent && (
                    <section className="rounded-lg border border-neutral-200 bg-white p-6" aria-labelledby="referrals-heading">
                        <h2 id="referrals-heading" className="text-h4 text-neutral-900">
                            Invite friends
                        </h2>
                        <p className="text-body-sm mt-2 text-neutral-600">
                            Share your invite link. When a friend you invited has a task approved, you get up to {referralPercent}% of their reward on
                            top. Ellipzo pays it from its own fee, so your friend still gets their full reward.
                        </p>
                    </section>
                )}

                <p className="text-body-sm text-center text-neutral-500">
                    Ellipzo is not an investment platform. You only earn for tasks you complete and that are approved.
                </p>
            </div>
        </>
    );
}

Earn.layout = (page: ReactElement) => <PublicLayout>{page as ReactNode}</PublicLayout>;
