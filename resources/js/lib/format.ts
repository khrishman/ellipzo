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

/**
 * reward x slots as a USD string with cents, or null while either input
 * isn't a valid number yet. Uses integer micro-dollars (the ledger's
 * scale) so there's no floating point drift.
 */
export function budgetPreview(reward: string, slots: string): string | null {
    if (!/^\d+(\.\d{1,6})?$/.test(reward) || !/^\d+$/.test(slots)) {
        return null;
    }

    const [whole, fraction = ''] = reward.split('.');
    const micros = BigInt(whole) * 1_000_000n + BigInt(fraction.padEnd(6, '0'));
    const total = micros * BigInt(slots);
    const dollars = total / 1_000_000n;
    const cents = ((total % 1_000_000n) / 10_000n).toString().padStart(2, '0');

    return `${dollars}.${cents}`;
}
