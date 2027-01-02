import { afterEach, describe, expect, it } from 'vitest';

import { FINGERPRINT_COOKIE, fingerprintTraits, setDeviceFingerprintCookie } from './device';

afterEach(() => {
    document.cookie = `${FINGERPRINT_COOKIE}=; path=/; max-age=0`;
});

describe('device fingerprint cookie', () => {
    it('builds the same trait string every time for one browser', () => {
        expect(fingerprintTraits()).toBe(fingerprintTraits());
        expect(fingerprintTraits().split('|')).toHaveLength(11);
    });

    it('stores a short hex hash the server accepts', async () => {
        const value = await setDeviceFingerprintCookie();

        expect(value).toMatch(/^[a-f0-9]{32}$/);
        expect(document.cookie).toContain(`${FINGERPRINT_COOKIE}=${value}`);
    });
});
