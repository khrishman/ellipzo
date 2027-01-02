import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import PublicLayout from '@/layouts/public-layout';

interface HelpProps {
    facts: {
        holdDays: number;
        newAccountHoldDays: number;
        newAccountAgeDays: number;
        payoutMinimumUsd: string;
        reopenDays: number;
    };
    signedIn: boolean;
}

interface Question {
    question: string;
    answer: ReactNode;
}

function trimUsd(value: string): string {
    return value.replace(/\.00$/, '');
}

function sections(facts: HelpProps['facts']): { title: string; questions: Question[] }[] {
    return [
        {
            title: 'Earning',
            questions: [
                {
                    question: 'When do I get paid for a task?',
                    answer: (
                        <>
                            After you send proof, the advertiser or our team reviews it. Once it is approved, the reward is held for {facts.holdDays}{' '}
                            days ({facts.newAccountHoldDays} days if your account is less than {facts.newAccountAgeDays} days old), then it moves to
                            your available balance and you can withdraw it.
                        </>
                    ),
                },
                {
                    question: 'Why was my task not approved?',
                    answer: (
                        <>
                            The reason is shown on your{' '}
                            <Link href="/submissions" className="focus-ring rounded-sm text-brand-700 underline">
                                Submissions
                            </Link>{' '}
                            page. If you think it was a mistake, open a support request about that task and tell us why.
                        </>
                    ),
                },
            ],
        },
        {
            title: 'Withdrawals',
            questions: [
                {
                    question: 'How do I withdraw my money?',
                    answer: (
                        <>
                            Go to{' '}
                            <Link href="/withdrawals" className="focus-ring rounded-sm text-brand-700 underline">
                                Withdrawals
                            </Link>
                            , choose a payout method (eSewa or Khalti in Nepal, USDT or USDC elsewhere) and enter your wallet number or address. The
                            minimum is ${trimUsd(facts.payoutMinimumUsd)}. Our team sends the money and we let you know when it is paid.
                        </>
                    ),
                },
                {
                    question: 'Why is my withdrawal held for a check?',
                    answer: 'When the same wallet number is used by more than one Ellipzo account, our team checks the withdrawal before paying it. You don’t need to do anything; we will pay it or tell you why not.',
                },
            ],
        },
        {
            title: 'Advertising',
            questions: [
                {
                    question: 'How do I add funds?',
                    answer: (
                        <>
                            On the{' '}
                            <Link href="/advertise/funds" className="focus-ring rounded-sm text-brand-700 underline">
                                Funds
                            </Link>{' '}
                            page, send money to our eSewa or Khalti account, then enter the amount and the transaction ID. Our team finds the payment
                            and adds it to your advertising balance in USD.
                        </>
                    ),
                },
                {
                    question: 'Does Ellipzo charge a fee?',
                    answer: 'Yes. Ellipzo takes a platform fee on each approved task. You see the cost per task and the total budget before you send a campaign for review.',
                },
            ],
        },
        {
            title: 'Support requests',
            questions: [
                {
                    question: 'How long does a reply take?',
                    answer: 'Our team answers requests in the order they arrive. We let you know on Ellipzo (and by email, unless you turned it off) as soon as someone replies.',
                },
                {
                    question: 'What if my problem comes back after a request is closed?',
                    answer: `Reply on the closed request within ${facts.reopenDays} days and it opens again. After that, open a new request.`,
                },
            ],
        },
    ];
}

export default function Help({ facts, signedIn }: HelpProps) {
    return (
        <>
            <Head title="Help" />
            <div className="mx-auto max-w-[760px] space-y-10 px-4 py-16 sm:px-6 lg:px-8">
                <div className="space-y-3">
                    <h1 className="text-h1 text-neutral-900">Help</h1>
                    <p className="text-body-lg text-neutral-600">
                        Answers to the questions we hear most. If yours isn't here, our support team can help.
                    </p>
                </div>

                {sections(facts).map((section) => (
                    <section key={section.title} className="space-y-3" aria-labelledby={`help-${section.title}`}>
                        <h2 id={`help-${section.title}`} className="text-h3 text-neutral-900">
                            {section.title}
                        </h2>
                        <div className="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-white">
                            {section.questions.map((item) => (
                                <details key={item.question} className="group p-4">
                                    <summary className="text-body focus-ring cursor-pointer rounded-sm font-medium text-neutral-900">
                                        {item.question}
                                    </summary>
                                    <p className="text-body mt-2 text-neutral-600">{item.answer}</p>
                                </details>
                            ))}
                        </div>
                    </section>
                ))}

                <section className="space-y-3 rounded-lg border border-neutral-200 bg-white p-6" aria-labelledby="contact-heading">
                    <h2 id="contact-heading" className="text-h3 text-neutral-900">
                        Still need help?
                    </h2>
                    {signedIn ? (
                        <>
                            <p className="text-body text-neutral-600">
                                Send a request to our support team. You can link it to a task, withdrawal, deposit or campaign so we can find it
                                quickly.
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <Button asChild>
                                    <Link href="/support/new">Contact support</Link>
                                </Button>
                                <Button asChild variant="secondary">
                                    <Link href="/support">My requests</Link>
                                </Button>
                            </div>
                        </>
                    ) : (
                        <>
                            <p className="text-body text-neutral-600">Sign in to send a request to our support team and follow the replies.</p>
                            <Button asChild>
                                <Link href="/login">Sign in to contact support</Link>
                            </Button>
                        </>
                    )}
                </section>
            </div>
        </>
    );
}

Help.layout = (page: ReactElement) => <PublicLayout>{page as ReactNode}</PublicLayout>;
