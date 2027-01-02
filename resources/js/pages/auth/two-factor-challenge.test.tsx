import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { mockPost } = vi.hoisted(() => ({ mockPost: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...props }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
    useForm: (initialData: Record<string, unknown>) => {
        const [data, setDataState] = useState(initialData);

        return {
            data,
            setData: (key: string, value: unknown) => setDataState((prev) => ({ ...prev, [key]: value })),
            post: (url: string) => mockPost(url, data),
            processing: false,
            errors: {},
            reset: vi.fn(),
        };
    },
}));

import TwoFactorChallenge from './two-factor-challenge';

beforeEach(() => mockPost.mockClear());

describe('Two-step login page', () => {
    it('sends the code from the app', async () => {
        const user = userEvent.setup();
        render(<TwoFactorChallenge />);

        await user.type(screen.getByLabelText('6-digit code from your app'), '123456');
        await user.click(screen.getByRole('button', { name: 'Log in' }));

        expect(mockPost).toHaveBeenCalledWith('/two-factor-challenge', { code: '123456', recovery_code: '' });
    });

    it('can switch to a recovery code', async () => {
        const user = userEvent.setup();
        render(<TwoFactorChallenge />);

        await user.click(screen.getByRole('button', { name: 'Use a recovery code' }));
        await user.type(screen.getByLabelText('Recovery code'), 'abcde-12345');
        await user.click(screen.getByRole('button', { name: 'Log in' }));

        expect(mockPost).toHaveBeenCalledWith('/two-factor-challenge', { code: '', recovery_code: 'abcde-12345' });
    });
});
