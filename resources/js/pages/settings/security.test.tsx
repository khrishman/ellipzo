import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { mockSubmit, mockRouterPost } = vi.hoisted(() => ({ mockSubmit: vi.fn(), mockRouterPost: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { post: mockRouterPost },
    useForm: (initialData: Record<string, unknown>) => {
        const [data, setDataState] = useState(initialData);

        return {
            data,
            setData: (key: string, value: unknown) => setDataState((prev) => ({ ...prev, [key]: value })),
            post: (url: string) => mockSubmit('post', url, data),
            delete: (url: string) => mockSubmit('delete', url, data),
            processing: false,
            errors: {},
            reset: vi.fn(),
        };
    },
}));

import Security, { type SecurityProps } from './security';

const off: SecurityProps = {
    twoFactor: { enabled: false, confirmedAt: null, recoveryCodesLeft: 0, setup: null },
    recoveryCodes: null,
    requiredForStaff: false,
};

beforeEach(() => {
    mockSubmit.mockClear();
    mockRouterPost.mockClear();
});

describe('Security settings page', () => {
    it('starts setup when two-step login is off', async () => {
        const user = userEvent.setup();
        render(<Security {...off} requiredForStaff />);

        expect(screen.getByText(/Your staff role needs two-step login/)).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Set up two-step login' }));
        expect(mockRouterPost).toHaveBeenCalledWith('/settings/security/two-factor', {}, expect.anything());
    });

    it('shows the setup key and confirms the first code', async () => {
        const user = userEvent.setup();
        render(<Security {...off} twoFactor={{ ...off.twoFactor, setup: { secret: 'ABCD EFGH', otpauthUrl: 'otpauth://totp/x' } }} />);

        expect(screen.getByText('ABCD EFGH')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Open it in your app' })).toHaveAttribute('href', 'otpauth://totp/x');

        await user.type(screen.getByLabelText('6-digit code'), '123456');
        await user.click(screen.getByRole('button', { name: 'Turn on two-step login' }));
        expect(mockSubmit).toHaveBeenCalledWith('post', '/settings/security/two-factor/confirm', { code: '123456' });
    });

    it('shows new recovery codes once and lets the user turn it off with a code', async () => {
        const user = userEvent.setup();
        render(
            <Security
                {...off}
                twoFactor={{ enabled: true, confirmedAt: '2027-01-02T00:00:00Z', recoveryCodesLeft: 8, setup: null }}
                recoveryCodes={['aaaaa-bbbbb', 'ccccc-ddddd']}
                status="two-factor-enabled"
            />,
        );

        expect(screen.getByRole('list', { name: 'Recovery codes' })).toHaveTextContent('aaaaa-bbbbb');
        expect(screen.getByRole('status')).toHaveTextContent('Two-step login is on.');

        await user.type(screen.getByLabelText(/to turn two-step login off/), '654321');
        await user.click(screen.getByRole('button', { name: 'Turn off two-step login' }));
        expect(mockSubmit).toHaveBeenCalledWith('delete', '/settings/security/two-factor', { code: '654321' });
    });
});
