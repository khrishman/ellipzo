import { Head, Link } from '@inertiajs/react';
import type { ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import PublicLayout from '@/layouts/public-layout';

interface AdvertiseProps {
    platformFeePercent?: string;
    platformFeeMode?: 'on_top' | 'from_reward';
}

const STEPS = [
    {
        title: 'Add funds',
        text: 'Top up your advertising balance with a local wallet or crypto. Our team confirms each deposit before it is added.',
    },
    {
        title: 'Create a campaign',
        text: 'Describe the task, say what proof you need, pick a reward per task and how many people can do it. We check every campaign before it goes live.',
    },
    {
        title: 'Review the work',
        text: 'People send proof when they finish. You approve or reject each one, and you only pay for work you approve.',
    },
];

export default function Advertise({ platformFeePercent = '10', platformFeeMode = 'on_top' }: AdvertiseProps) {
    return (
        <>
            <Head title="Advertise" />
            <div className="mx-auto max-w-[960px] space-y-12 px-4 py-16 sm:px-6 lg:px-8">
                <div className="space-y-4 text-center">
                    <h1 className="text-h1 text-neutral-900">Get real people to do simple tasks for your brand</h1>
                    <p className="text-body-lg mx-auto max-w-2xl text-neutral-600">
                        Follows, sign-ups, app installs, quick feedback: set the task, set the reward, and pay only for the work you approve.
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

                <ol className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    {STEPS.map((step, index) => (
                        <li key={step.title} className="rounded-lg border border-neutral-200 bg-white p-6">
                            <p className="text-caption font-semibold text-brand-700">Step {index + 1}</p>
                            <h2 className="text-h4 mt-1 text-neutral-900">{step.title}</h2>
                            <p className="text-body-sm mt-2 text-neutral-600">{step.text}</p>
                        </li>
                    ))}
                </ol>

                <div className="rounded-lg border border-neutral-200 bg-white p-6">
                    <h2 className="text-h4 text-neutral-900">What it costs</h2>
                    <p className="text-body-sm mt-2 text-neutral-600">
                        You choose the reward for each task.{' '}
                        {platformFeeMode === 'from_reward'
                            ? `Ellipzo keeps a ${platformFeePercent}% platform fee from each reward.`
                            : `Ellipzo adds a ${platformFeePercent}% platform fee on top, so the person doing the task gets the full reward.`}{' '}
                        The budget is set aside when your campaign goes live, and anything not used comes back to your balance when it ends.
                    </p>
                </div>
            </div>
        </>
    );
}

Advertise.layout = (page: ReactElement) => <PublicLayout>{page as ReactNode}</PublicLayout>;
