import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEventHandler, ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';

interface PendingDocument {
    slug: string;
    title: string;
    version: string;
}

interface LegalAcceptanceProps {
    documents: PendingDocument[];
    status?: string | null;
}

export default function LegalAcceptance({ documents, status = null }: LegalAcceptanceProps) {
    const { data, setData, post, processing, errors } = useForm<{ accept: boolean }>({ accept: false });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post('/legal-acceptance');
    };

    const linkClass = 'focus-ring rounded-sm font-medium text-brand-700 hover:text-brand-800';

    return (
        <>
            <Head title="Terms and privacy" />
            <div className="max-w-[640px] space-y-6">
                <h1 className="text-h1 text-neutral-900">Terms and privacy</h1>

                {status === 'legal-accepted' && (
                    <p
                        className="text-body-sm rounded-md border border-status-success-border bg-status-success-bg p-3 text-status-success-text"
                        role="status"
                    >
                        Thanks, you&rsquo;ve accepted the latest documents.
                    </p>
                )}

                {documents.length === 0 ? (
                    <div className="space-y-3">
                        <p className="text-body text-neutral-600">You&rsquo;ve accepted the latest Terms of Service and Privacy Policy.</p>
                        <Link href="/dashboard" className={linkClass}>
                            Back to dashboard
                        </Link>
                    </div>
                ) : (
                    <form onSubmit={submit} className="space-y-5 rounded-lg border border-neutral-200 bg-white p-6" noValidate>
                        <p className="text-body text-neutral-700">
                            Please read and accept the following before you keep earning or advertising on Ellipzo:
                        </p>

                        <ul className="space-y-2">
                            {documents.map((document) => (
                                <li key={document.slug} className="text-body-sm text-neutral-700">
                                    <Link href={`/legal/${document.slug}`} target="_blank" className={linkClass}>
                                        {document.title}
                                    </Link>{' '}
                                    <span className="text-neutral-500">(version {document.version})</span>
                                </li>
                            ))}
                        </ul>

                        <div>
                            <label className="flex items-start gap-2">
                                <input
                                    id="accept"
                                    name="accept"
                                    type="checkbox"
                                    checked={data.accept}
                                    onChange={(e) => setData('accept', e.target.checked)}
                                    aria-invalid={errors.accept ? 'true' : undefined}
                                    aria-describedby={errors.accept ? 'accept-error' : undefined}
                                    className="focus-ring mt-0.5 size-4 rounded border-neutral-300 text-brand-600"
                                />
                                <span className="text-body-sm text-neutral-700">I have read and agree to the documents listed above.</span>
                            </label>
                            {errors.accept && (
                                <p id="accept-error" className="text-body-sm mt-1.5 text-danger-text">
                                    {errors.accept}
                                </p>
                            )}
                        </div>

                        <Button type="submit" isLoading={processing}>
                            Accept and continue
                        </Button>
                    </form>
                )}
            </div>
        </>
    );
}

LegalAcceptance.layout = (page: ReactElement) => <AppLayout pageTitle="Terms and privacy">{page as ReactNode}</AppLayout>;
