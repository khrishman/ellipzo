import type { PublicPayoutMethod } from '@/types/public';

function countryName(code: string): string {
    try {
        return new Intl.DisplayNames(['en'], { type: 'region' }).of(code) ?? code;
    } catch {
        return code;
    }
}

function list(codes: string[]): string {
    const names = codes.map(countryName);

    if (names.length <= 1) {
        return names.join('');
    }

    return `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
}

/** Where a payout method is offered, in plain words: "Nepal", "Outside Nepal", "Every country". */
export function payoutRegion(method: Pick<PublicPayoutMethod, 'countries' | 'exceptCountries'>): string {
    if (method.countries.length > 0) {
        const allowed = method.countries.filter((code) => !method.exceptCountries.includes(code));

        return list(allowed);
    }

    if (method.exceptCountries.length > 0) {
        return `Outside ${list(method.exceptCountries)}`;
    }

    return 'Every country';
}

/** "$0.50 fee under $10" / "No fee" for a payout method. */
export function payoutFee(method: Pick<PublicPayoutMethod, 'fee' | 'feeFreeFrom'>): string {
    if (!method.fee) {
        return 'No fee';
    }

    const fee = `$${method.fee.formatted}`;

    return method.feeFreeFrom ? `${fee} fee under $${method.feeFreeFrom.formatted}` : `${fee} fee`;
}
