import { describe, expect, it } from 'vitest';

import { budgetPreview, localInputToIso } from './format';

describe('budgetPreview', () => {
    it('multiplies reward by slots without floating point drift', () => {
        expect(budgetPreview('0.1', '3')).toBe('0.30');
        expect(budgetPreview('0.25', '40')).toBe('10.00');
        expect(budgetPreview('1.333333', '3')).toBe('3.99');
    });

    it('returns null until both inputs are valid', () => {
        expect(budgetPreview('', '3')).toBeNull();
        expect(budgetPreview('0.5', '')).toBeNull();
        expect(budgetPreview('abc', '3')).toBeNull();
        expect(budgetPreview('0.1234567', '3')).toBeNull();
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
