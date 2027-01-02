import { Head, router, useForm } from '@inertiajs/react';
import type { FormEventHandler, ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { inputClass } from '@/lib/admin';

export interface SecurityProps {
    twoFactor: {
        enabled: boolean;
        confirmedAt: string | null;
        recoveryCodesLeft: number;
        setup: { secret: string; otpauthUrl: string } | null;
    };
    recoveryCodes: string[] | null;
    requiredForStaff: boolean;
    status?: string | null;
}

const statusMessages: Record<string, string> = {
    'two-factor-enabled': 'Two-step login is on. Save your recovery codes below.',
    'two-factor-disabled': 'Two-step login is off.',
    'recovery-codes-regenerated': 'New recovery codes are ready. The old ones no longer work.',
    'two-factor-required': 'Turn on two-step login to open the admin area.',
};

function CodeForm({
    url,
    method,
    field,
    label,
    button,
    variant,
}: {
    url: string;
    method: 'post' | 'delete';
    field: string;
    label: string;
    button: string;
    variant?: 'secondary' | 'danger';
}) {
    const form = useForm({ code: '' });
    const error = (form.errors as Record<string, string | undefined>)[field] ?? form.errors.code;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form[method](url, { preserveScroll: true, onSuccess: () => form.reset('code') });
    };

    return (
        <form onSubmit={submit} className="space-y-2" noValidate>
            <label htmlFor={`${field}-input`} className="text-label block text-neutral-700">
                {label}
            </label>
            <input
                id={`${field}-input`}
                type="text"
                inputMode="text"
                autoComplete="one-time-code"
                maxLength={20}
                value={form.data.code}
                onChange={(e) => form.setData('code', e.target.value)}
                aria-invalid={error ? 'true' : undefined}
                className={inputClass}
            />
            {error && <p className="text-body-sm text-danger-text">{error}</p>}
            <Button type="submit" variant={variant} disabled={form.processing}>
                {button}
            </Button>
        </form>
    );
}

export default function Security({ twoFactor, recoveryCodes, requiredForStaff, status }: SecurityProps) {
    const message = status ? statusMessages[status] : undefined;

    return (
        <>
            <Head title="Security settings" />

            <div className="max-w-lg space-y-6">
                <div>
                    <h1 className="text-h2 text-neutral-900">Security</h1>
                    <p className="text-body-sm mt-1 text-neutral-500">
                        Two-step login asks for a code from an authenticator app (such as Google Authenticator or Authy) after your password, so a
                        stolen password alone can't open your account.
                    </p>
                </div>

                {message && (
                    <p
                        role="status"
                        className="text-body-sm rounded-md border border-status-success-border bg-status-success-bg p-3 text-status-success-text"
                    >
                        {message}
                    </p>
                )}

                {requiredForStaff && !twoFactor.enabled && (
                    <p className="text-body-sm rounded-md border border-warning-border bg-warning-bg p-3 text-warning-text">
                        Your staff role needs two-step login before the admin area opens.
                    </p>
                )}

                {recoveryCodes && (
                    <section className="space-y-2 rounded-lg border border-neutral-200 bg-white p-4">
                        <h2 className="text-h4 text-neutral-900">Your recovery codes</h2>
                        <p className="text-body-sm text-neutral-600">
                            Each code works once if you lose your phone. Keep them somewhere safe: this is the only time they are shown.
                        </p>
                        <ul aria-label="Recovery codes" className="grid grid-cols-2 gap-2 font-mono text-sm text-neutral-900">
                            {recoveryCodes.map((code) => (
                                <li key={code}>{code}</li>
                            ))}
                        </ul>
                    </section>
                )}

                {twoFactor.enabled ? (
                    <section className="space-y-6">
                        <p className="text-body text-neutral-900">
                            Two-step login is <strong>on</strong>. You have {twoFactor.recoveryCodesLeft} recovery code
                            {twoFactor.recoveryCodesLeft === 1 ? '' : 's'} left.
                        </p>
                        <CodeForm
                            url="/settings/security/two-factor/recovery-codes"
                            method="post"
                            field="regenerate_code"
                            label="Code from your app, to make new recovery codes"
                            button="Make new recovery codes"
                            variant="secondary"
                        />
                        <CodeForm
                            url="/settings/security/two-factor"
                            method="delete"
                            field="disable_code"
                            label="Code from your app (or a recovery code), to turn two-step login off"
                            button="Turn off two-step login"
                            variant="danger"
                        />
                    </section>
                ) : twoFactor.setup ? (
                    <section className="space-y-4">
                        <ol className="text-body-sm list-decimal space-y-2 pl-5 text-neutral-700">
                            <li>Open your authenticator app and add an account by entering a setup key.</li>
                            <li>
                                Enter this key:{' '}
                                <code className="rounded bg-neutral-100 px-1.5 py-0.5 font-mono text-neutral-900">{twoFactor.setup.secret}</code>
                                <span className="block">
                                    On this phone?{' '}
                                    <a href={twoFactor.setup.otpauthUrl} className="focus-ring text-brand-700 hover:underline">
                                        Open it in your app
                                    </a>
                                    .
                                </span>
                            </li>
                            <li>Type the 6-digit code the app shows.</li>
                        </ol>
                        <CodeForm
                            url="/settings/security/two-factor/confirm"
                            method="post"
                            field="code"
                            label="6-digit code"
                            button="Turn on two-step login"
                        />
                    </section>
                ) : (
                    <section className="space-y-3">
                        <p className="text-body text-neutral-900">
                            Two-step login is <strong>off</strong>.
                        </p>
                        <Button type="button" onClick={() => router.post('/settings/security/two-factor', {}, { preserveScroll: true })}>
                            Set up two-step login
                        </Button>
                    </section>
                )}
            </div>
        </>
    );
}

Security.layout = (page: ReactElement) => <AppLayout pageTitle="Security">{page as ReactNode}</AppLayout>;
