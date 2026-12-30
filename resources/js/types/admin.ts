import type { MoneyAmount } from '@/types/campaigns';

export interface Pagination {
    currentPage: number;
    lastPage: number;
    total: number;
    previousUrl: string | null;
    nextUrl: string | null;
}

export interface AuditChange {
    field: string;
    before: string | null;
    after: string | null;
}

export interface AuditRow {
    id: number;
    action: string;
    actionLabel: string;
    actor: { id: number; name: string; email: string } | null;
    target: { type: string; typeLabel: string; name: string | null; detail: string | null; href: string | null };
    changes: AuditChange[];
    reason: string;
    occurredAt: string | null;
}

export interface Option {
    value: string;
    label: string;
}

export interface BalanceRow {
    accountType: string;
    label: string;
    amount: MoneyAmount;
}
