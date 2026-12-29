import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { mockPost, mockErrors } = vi.hoisted(() => ({
    mockPost: vi.fn(),
    mockErrors: { current: {} as Record<string, string> },
}));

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
            errors: mockErrors.current,
        };
    },
}));

import LegalAcceptance from './legal-acceptance';

const documents = [
    { slug: 'terms', title: 'Terms of Service', version: '2026-12-29' },
    { slug: 'privacy', title: 'Privacy Policy', version: '2026-12-29' },
];

describe('Legal acceptance page', () => {
    beforeEach(() => {
        mockPost.mockClear();
        mockErrors.current = {};
    });

    it('lists each pending document with a link and its version', () => {
        render(<LegalAcceptance documents={documents} />);

        expect(screen.getByRole('link', { name: 'Terms of Service' })).toHaveAttribute('href', '/legal/terms');
        expect(screen.getByRole('link', { name: 'Privacy Policy' })).toHaveAttribute('href', '/legal/privacy');
        expect(screen.getAllByText('(version 2026-12-29)')).toHaveLength(2);
    });

    it('sends only the agree checkbox when the user accepts', async () => {
        render(<LegalAcceptance documents={documents} />);

        await userEvent.click(screen.getByRole('checkbox'));
        await userEvent.click(screen.getByRole('button', { name: 'Accept and continue' }));

        expect(mockPost).toHaveBeenCalledWith('/legal-acceptance', { accept: true });
    });

    it('shows the validation message for the checkbox', () => {
        mockErrors.current = { accept: 'Tick the box to accept the updated documents.' };

        render(<LegalAcceptance documents={documents} />);

        expect(screen.getByText('Tick the box to accept the updated documents.')).toBeInTheDocument();
    });

    it('says the user is up to date when nothing is pending', () => {
        render(<LegalAcceptance documents={[]} status="legal-accepted" />);

        expect(screen.getByText(/accepted the latest documents/i)).toBeInTheDocument();
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Back to dashboard' })).toHaveAttribute('href', '/dashboard');
    });
});
