import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { mockPatch } = vi.hoisted(() => ({ mockPatch: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    useForm: (initialData: Record<string, unknown>) => {
        const [data, setDataState] = useState(initialData);

        return {
            data,
            setData: (key: string, value: unknown) => setDataState((prev) => ({ ...prev, [key]: value })),
            patch: (url: string) => mockPatch(url, data),
            processing: false,
            errors: {},
        };
    },
}));

import NotificationSettings from './notifications';

const groups = [
    {
        label: 'Earn',
        types: [
            { type: 'submission_approved', label: 'Task approved', email: false, emailByDefault: false },
            { type: 'submission_rejected', label: 'Task not approved', email: true, emailByDefault: true },
        ],
    },
    {
        label: 'Withdrawals',
        types: [{ type: 'withdrawal_paid', label: 'Withdrawal paid', email: true, emailByDefault: true }],
    },
];

beforeEach(() => mockPatch.mockClear());

describe('Notification settings page', () => {
    it('shows each type with its current email choice', () => {
        render(<NotificationSettings groups={groups} canEmail />);

        expect(screen.getByRole('group', { name: 'Earn' })).toBeInTheDocument();
        expect(screen.getByLabelText('Task approved')).not.toBeChecked();
        expect(screen.getByLabelText('Withdrawal paid')).toBeChecked();
        expect(screen.queryByText(/verify your email/)).not.toBeInTheDocument();
    });

    it('saves the changed choices', async () => {
        const user = userEvent.setup();
        render(<NotificationSettings groups={groups} canEmail />);

        await user.click(screen.getByLabelText('Task approved'));
        await user.click(screen.getByLabelText('Withdrawal paid'));
        await user.click(screen.getByRole('button', { name: 'Save email choices' }));

        expect(mockPatch).toHaveBeenCalledWith('/settings/notifications', {
            email: { submission_approved: true, submission_rejected: true, withdrawal_paid: false },
        });
    });

    it('says emails wait for a verified address', () => {
        render(<NotificationSettings groups={groups} canEmail={false} status="notification-preferences-updated" />);

        expect(screen.getByText(/Emails start once you verify your email address/)).toBeInTheDocument();
        expect(screen.getByText('Your email choices are saved.')).toBeInTheDocument();
    });
});
