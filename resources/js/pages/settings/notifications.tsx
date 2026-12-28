import { Head, useForm } from '@inertiajs/react';
import type { FormEventHandler, ReactElement, ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';

interface PreferenceType {
    type: string;
    label: string;
    email: boolean;
    emailByDefault: boolean;
}

interface PreferenceGroup {
    label: string;
    types: PreferenceType[];
}

interface NotificationSettingsProps {
    groups: PreferenceGroup[];
    canEmail: boolean;
    status?: string | null;
}

interface PreferenceForm {
    email: Record<string, boolean>;
}

export default function NotificationSettings({ groups, canEmail, status }: NotificationSettingsProps) {
    const initial: Record<string, boolean> = {};
    groups.forEach((group) => group.types.forEach((item) => (initial[item.type] = item.email)));

    const { data, setData, patch, processing } = useForm<PreferenceForm>({ email: initial });

    const toggle = (type: string, checked: boolean) => setData('email', { ...data.email, [type]: checked });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();

        patch('/settings/notifications', { preserveScroll: true });
    };

    return (
        <>
            <Head title="Notification settings" />

            <div className="max-w-2xl space-y-6">
                <div>
                    <h1 className="text-h2 text-neutral-900">Notification settings</h1>
                    <p className="text-body-sm mt-1 text-neutral-500">
                        Every notice shows on your Notifications page. Tick the ones you also want by email.
                    </p>
                </div>

                {status === 'notification-preferences-updated' && (
                    <p className="text-body-sm rounded-md border border-status-success-border bg-status-success-bg p-3 text-status-success-text">
                        Your email choices are saved.
                    </p>
                )}

                {!canEmail && (
                    <p className="text-body-sm rounded-md border border-neutral-200 bg-white p-3 text-neutral-600">
                        Emails start once you verify your email address.
                    </p>
                )}

                <form onSubmit={submit} className="space-y-6" noValidate>
                    {groups.map((group) => (
                        <fieldset key={group.label} className="rounded-md border border-neutral-200 bg-white p-4">
                            <legend className="text-label px-1 text-neutral-900">{group.label}</legend>
                            <div className="space-y-3">
                                {group.types.map((item) => {
                                    const id = `email-${item.type}`;

                                    return (
                                        <div key={item.type} className="flex items-center justify-between gap-4">
                                            <label htmlFor={id} className="text-body-sm text-neutral-700">
                                                {item.label}
                                            </label>
                                            <span className="flex items-center gap-2">
                                                <input
                                                    id={id}
                                                    type="checkbox"
                                                    checked={data.email[item.type] ?? false}
                                                    onChange={(e) => toggle(item.type, e.target.checked)}
                                                    className="focus-ring size-4 rounded border-neutral-300"
                                                />
                                                <span className="text-caption text-neutral-500" aria-hidden="true">
                                                    Email
                                                </span>
                                            </span>
                                        </div>
                                    );
                                })}
                            </div>
                        </fieldset>
                    ))}

                    <Button type="submit" isLoading={processing} disabled={processing}>
                        Save email choices
                    </Button>
                </form>
            </div>
        </>
    );
}

NotificationSettings.layout = (page: ReactElement) => <AppLayout pageTitle="Notification settings">{page as ReactNode}</AppLayout>;
