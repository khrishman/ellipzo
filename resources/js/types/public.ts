import type { MoneyAmount } from '@/types/campaigns';

export interface PublicPayoutMethod {
    label: string;
    kind: 'wallet' | 'crypto';
    /** ISO country codes the method is limited to; empty means every country. */
    countries: string[];
    /** ISO country codes the method is not offered in. */
    exceptCountries: string[];
    /** The smallest withdrawal with this method (the site minimum or the method's own, whichever is higher). */
    minimum: MoneyAmount;
    fee: MoneyAmount | null;
    feeFreeFrom: MoneyAmount | null;
}

/** Facts the Earn and How it works pages show, all read from the site's own settings. */
export interface PublicEarnFacts {
    holdDays: number;
    newAccountHoldDays: number;
    newAccountAgeDays: number;
    reviewDays: number;
    minimumWithdrawal: MoneyAmount;
    referralPercent: string | null;
    payoutMethods: PublicPayoutMethod[];
}
