import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ url: '/admin', props: {}, component: '', version: null }),
    Link: ({ href, children, ...props }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...props}>
            {children}
        </a>
    ),
}));

import { AdminNav } from './admin-nav';

describe('AdminNav', () => {
    it('renders every item when no permission list is supplied, without enforcing any authorization itself', () => {
        render(<AdminNav />);

        expect(screen.getByRole('link', { name: /overview/i })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /staff access/i })).toBeInTheDocument();
        // Finance/Disputes have no working route yet, so they never
        // render as links even when every permission is present.
        expect(screen.queryByRole('link', { name: /^finance$/i })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /^disputes$/i })).not.toBeInTheDocument();
    });

    it('filters to only the items matching the supplied permissions, but always keeps items with no requirement', () => {
        render(<AdminNav permissions={['admin.overview.view', 'staff.view']} />);

        expect(screen.getByRole('link', { name: /overview/i })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /staff access/i })).toBeInTheDocument();

        // Campaigns requires a permission this list does not include.
        expect(screen.queryByText(/^campaigns$/i)).not.toBeInTheDocument();
    });

    it('renders nothing when the permission list is empty and every item requires a permission', () => {
        render(<AdminNav permissions={[]} />);

        expect(screen.queryByRole('link', { name: /overview/i })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /staff access/i })).not.toBeInTheDocument();
    });

    it('renders the Deposits item only with deposits.review, linking to /admin/deposits', () => {
        const { rerender } = render(<AdminNav permissions={['deposits.review']} />);

        expect(screen.getByRole('link', { name: /deposits/i })).toHaveAttribute('href', '/admin/deposits');

        rerender(<AdminNav permissions={['withdrawals.review']} />);
        expect(screen.queryByRole('link', { name: /deposits/i })).not.toBeInTheDocument();
    });

    it('marks the current route with aria-current="page"', () => {
        render(<AdminNav />);

        expect(screen.getByRole('link', { name: /overview/i })).toHaveAttribute('aria-current', 'page');
    });

    it('renders the Ledger item only when ledger.view is present, linking to /admin/ledger', () => {
        render(<AdminNav permissions={['ledger.view']} />);

        const link = screen.getByRole('link', { name: /ledger/i });
        expect(link).toHaveAttribute('href', '/admin/ledger');
        // A real, working item - never rendered with the "Soon" badge.
        expect(screen.queryByText(/soon/i)).not.toBeInTheDocument();
    });

    it('does not render the Ledger item without ledger.view', () => {
        render(<AdminNav permissions={['admin.overview.view', 'staff.view']} />);

        expect(screen.queryByRole('link', { name: /ledger/i })).not.toBeInTheDocument();
        expect(screen.queryByText(/^ledger$/i)).not.toBeInTheDocument();
    });

    it('renders unimplemented sections as disabled, non-interactive items rather than links', () => {
        render(<AdminNav permissions={['disputes.resolve', 'audit.view']} />);

        const disputes = screen.getByText(/^disputes$/i);
        expect(disputes.closest('a')).toBeNull();
        expect(disputes.closest('[aria-disabled="true"]')).not.toBeNull();

        // Reports is still unbuilt; Audit (same permission) is a real link.
        expect(screen.getByText(/^reports$/i).closest('a')).toBeNull();
        expect(screen.queryByRole('link', { name: /disputes/i })).not.toBeInTheDocument();
    });

    it('renders Users, Referrals, Settings and Audit as real links with their permissions', () => {
        render(<AdminNav permissions={['users.view', 'settings.manage', 'audit.view']} />);

        expect(screen.getByRole('link', { name: /^users$/i })).toHaveAttribute('href', '/admin/users');
        expect(screen.getByRole('link', { name: /^referrals$/i })).toHaveAttribute('href', '/admin/referrals');
        expect(screen.getByRole('link', { name: /^settings$/i })).toHaveAttribute('href', '/admin/settings');
        expect(screen.getByRole('link', { name: /^audit$/i })).toHaveAttribute('href', '/admin/audit');
    });

    it('hides Users and Referrals without users.view', () => {
        render(<AdminNav permissions={['campaigns.moderate']} />);

        expect(screen.queryByText(/^users$/i)).not.toBeInTheDocument();
        expect(screen.queryByText(/^referrals$/i)).not.toBeInTheDocument();
    });

    it('renders Campaigns and Submissions as real links for moderators', () => {
        render(<AdminNav permissions={['campaigns.moderate', 'submissions.moderate']} />);

        expect(screen.getByRole('link', { name: /campaigns/i })).toHaveAttribute('href', '/admin/campaigns');
        expect(screen.getByRole('link', { name: /submissions/i })).toHaveAttribute('href', '/admin/submissions');
    });

    it('renders Risk as a real link for staff with risk.review', () => {
        render(<AdminNav permissions={['risk.review']} />);

        expect(screen.getByRole('link', { name: /^risk$/i })).toHaveAttribute('href', '/admin/risk');
    });
});
