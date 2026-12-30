import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vitest';

const { mockPut } = vi.hoisted(() => ({ mockPut: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }: { href: string; children: React.ReactNode }) => <a href={href}>{children}</a>,
    usePage: () => ({ url: '/admin/settings', props: { auth: { permissions: [] }, errors: {} } }),
    useForm: (initialData: Record<string, unknown>) => {
        const [data, setDataState] = useState(initialData);

        return {
            data,
            setData: (key: string, value: unknown) => setDataState((prev) => ({ ...prev, [key]: value })),
            put: (url: string) => mockPut(url, data),
            processing: false,
            errors: {},
        };
    },
}));

import AdminSettings, { type AdminSettingsProps, type CountrySetting } from './index';

const country = (code: string, name: string, on = false): CountrySetting => ({
    code,
    name,
    registrationEnabled: on,
    earningEnabled: on,
    advertisingEnabled: false,
    depositsEnabled: false,
    withdrawalsEnabled: false,
    minimumAge: 18,
    notes: null,
});

const props: AdminSettingsProps = {
    countries: [country('IN', 'India'), country('NP', 'Nepal', true)],
    config: { campaigns: [{ label: 'Platform fee', value: '10.00%', env: 'CAMPAIGN_PLATFORM_FEE_PERCENT' }], payouts: [], referrals: [] },
    payoutMethods: [{ key: 'esewa', label: 'eSewa', enabled: true, countries: 'NP' }],
    depositMethods: [],
};

describe('AdminSettings', () => {
    it('lists only countries with something on until you search', async () => {
        const user = userEvent.setup();
        render(<AdminSettings {...props} />);

        expect(screen.getByText(/^Nepal/)).toBeInTheDocument();
        expect(screen.queryByText(/^India/)).not.toBeInTheDocument();

        await user.type(screen.getByLabelText('Find a country'), 'ind');
        expect(screen.getByText(/^India/)).toBeInTheDocument();
    });

    it('saves a country with a reason', async () => {
        const user = userEvent.setup();
        render(<AdminSettings {...props} />);

        await user.click(screen.getByRole('button', { name: /edit nepal/i }));
        await user.click(screen.getByLabelText('Advertising'));
        await user.type(screen.getByLabelText('Reason for this change'), 'Opening Nepal for ads.');
        await user.click(screen.getByRole('button', { name: 'Save country settings' }));

        expect(mockPut).toHaveBeenCalledWith(
            '/admin/settings/countries/NP',
            expect.objectContaining({ advertising_enabled: true, registration_enabled: true }),
        );
    });
});
