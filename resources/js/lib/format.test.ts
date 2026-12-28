import { describe, expect, it } from 'vitest';

import { campaignCostPreview, localInputToIso } from './format';

const ON_TOP = { basisPoints: 1000, percent: '10.00', mode: 'on_top' as const };
const FROM_REWARD = { basisPoints: 1000, percent: '10.00', mode: 'from_reward' as const };
const NO_FEE = { basisPoints: 0, percent: '0.00', mode: 'on_top' as const };

describe('campaignCostPreview', () => {
    it('adds the fee on top of the reward', () => {
        expect(campaignCostPreview('0.50', '40', ON_TOP)).toEqual({ feeEach: '0.05', workerEach: '0.50', costEach: '0.55', total: '22.00' });
    });

    it('takes the fee out of the reward', () => {
        expect(campaignCostPreview('0.50', '40', FROM_REWARD)).toEqual({ feeEach: '0.05', workerEach: '0.45', costEach: '0.50', total: '20.00' });
    });

    it('rounds the fee down to the micro-dollar like the server', () => {
        expect(campaignCostPreview('0.000015', '3', ON_TOP)).toEqual({
            feeEach: '0.000001',
            workerEach: '0.000015',
            costEach: '0.000016',
            total: '0.000048',
        });
    });

    it('is reward x slots with no fee', () => {
        expect(campaignCostPreview('1.333333', '3', NO_FEE)?.total).toBe('3.999999');
    });

    it('waits for valid numbers', () => {
        expect(campaignCostPreview('', '3', ON_TOP)).toBeNull();
        expect(campaignCostPreview('0.5', '', ON_TOP)).toBeNull();
        expect(campaignCostPreview('abc', '3', ON_TOP)).toBeNull();
        expect(campaignCostPreview('0.1234567', '3', ON_TOP)).toBeNull();
    });
});

describe('localInputToIso', () => {
    it('keeps empty values empty', () => {
        expect(localInputToIso('')).toBe('');
    });

    it('converts a local date-time to a UTC ISO string', () => {
        expect(localInputToIso('2027-01-02T03:04')).toBe(new Date('2027-01-02T03:04').toISOString());
    });
});
