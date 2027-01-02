import { Head, Link, useForm } from '@inertiajs/react';
import { type FormEventHandler, type ReactElement, type ReactNode, useState } from 'react';

import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/auth-layout';

export default function TwoFactorChallenge() {
    const [useRecovery, setUseRecovery] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({ code: '', recovery_code: '' });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        post('/two-factor-challenge', { onFinish: () => reset('code', 'recovery_code') });
    };

    const field = useRecovery ? 'recovery_code' : 'code';

    return (
        <>
            <Head title="Two-step login" />

            <form onSubmit={submit} className="space-y-5" noValidate>
                <div>
                    <label htmlFor={field} className="text-label block text-neutral-700">
                        {useRecovery ? 'Recovery code' : '6-digit code from your app'}
                    </label>
                    <input
                        id={field}
                        name={field}
                        type="text"
                        inputMode={useRecovery ? 'text' : 'numeric'}
                        autoComplete="one-time-code"
                        autoFocus
                        maxLength={20}
                        value={useRecovery ? data.recovery_code : data.code}
                        onChange={(e) => setData(field, e.target.value)}
                        aria-invalid={errors.code ? 'true' : undefined}
                        aria-describedby={errors.code ? 'code-error' : undefined}
                        className="focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
                    />
                    {errors.code && (
                        <p id="code-error" className="text-body-sm mt-1.5 text-danger-text">
                            {errors.code}
                        </p>
                    )}
                </div>

                <Button type="submit" className="w-full" disabled={processing}>
                    Log in
                </Button>

                <div className="text-body-sm flex items-center justify-between text-neutral-600">
                    <button
                        type="button"
                        className="focus-ring rounded-sm text-brand-700 hover:underline"
                        onClick={() => {
                            setUseRecovery(!useRecovery);
                            reset('code', 'recovery_code');
                        }}
                    >
                        {useRecovery ? 'Use the code from my app' : 'Use a recovery code'}
                    </button>
                    <Link href="/login" className="focus-ring rounded-sm hover:underline">
                        Start again
                    </Link>
                </div>
            </form>
        </>
    );
}

TwoFactorChallenge.layout = (page: ReactElement) => (
    <AuthLayout title="Two-step login" description="Enter the code from your authenticator app to finish logging in.">
        {page as ReactNode}
    </AuthLayout>
);
