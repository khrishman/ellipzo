import type { MoneyAmount } from '@/types/campaigns';

const dateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

export function formatDate(iso: string | null | undefined): string {
    return iso ? dateFormatter.format(new Date(iso)) : '';
}

export function formatMoney(amount: MoneyAmount): string {
    return `${amount.formatted} ${amount.currency}`;
}

/** ISO 8601 (any offset) to the value a datetime-local input expects, in the browser's time zone. */
export function isoToLocalInput(iso: string | null | undefined): string {
    if (!iso) {
        return '';
    }

    const date = new Date(iso);
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** A datetime-local value (browser time zone) to ISO 8601 in UTC, or '' when empty. */
export function localInputToIso(value: string): string {
    return value ? new Date(value).toISOString() : '';
}

export interface PlatformFeeSetting {
    basisPoints: number;
    percent: string;
    mode: 'on_top' | 'from_reward';
}

export interface CampaignCostPreview {
    feeEach: string;
    workerEach: string;
    costEach: string;
    total: string;
}

/** Micro-dollars as a USD string with at least two decimals, like the server's money format. */
function microsToUsd(micros: bigint): string {
    const whole = micros / 1_000_000n;
    const fraction = (micros % 1_000_000n).toString().padStart(6, '0').replace(/0+$/, '');

    return `${whole}.${fraction.padEnd(2, '0')}`;
}

/**
 * What a campaign costs with Ellipzo's platform fee, matching the server:
 * the fee per task is reward x rate rounded down to the micro-dollar, and
 * either added on top (advertiser pays reward + fee) or taken out of the
 * reward (worker gets reward - fee). Null while an input isn't valid yet.
 */
export function campaignCostPreview(reward: string, slots: string, fee: PlatformFeeSetting): CampaignCostPreview | null {
    if (!/^\d+(\.\d{1,6})?$/.test(reward) || !/^\d+$/.test(slots)) {
        return null;
    }

    const [whole, fraction = ''] = reward.split('.');
    const rewardMicros = BigInt(whole) * 1_000_000n + BigInt(fraction.padEnd(6, '0'));
    const feeMicros = (rewardMicros * BigInt(fee.basisPoints)) / 10_000n;
    const workerMicros = fee.mode === 'from_reward' ? rewardMicros - feeMicros : rewardMicros;
    const costMicros = workerMicros + feeMicros;

    return {
        feeEach: microsToUsd(feeMicros),
        workerEach: microsToUsd(workerMicros),
        costEach: microsToUsd(costMicros),
        total: microsToUsd(costMicros * BigInt(slots)),
    };
}

/** What adding `slots` slots costs at `costPerTask` (atomic micro-dollars), or null while the input isn't a whole number. */
export function topUpCost(costPerTask: MoneyAmount, slots: string): string | null {
    if (!/^\d+$/.test(slots)) {
        return null;
    }

    return microsToUsd(BigInt(costPerTask.atomic) * BigInt(slots));
}

/** True when `amount` (a USD string like "1.50") is more than `available`. */
export function exceedsBalance(amount: string, available: MoneyAmount): boolean {
    const [whole, fraction = ''] = amount.split('.');
    const micros = BigInt(whole) * 1_000_000n + BigInt(fraction.padEnd(6, '0').slice(0, 6));

    return micros > BigInt(available.atomic);
}
