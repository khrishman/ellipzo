export type TicketStatus = 'open' | 'answered' | 'closed';

export interface TicketSummary {
    id: string;
    reference: string;
    subject: string;
    category: string;
    categoryLabel: string;
    status: TicketStatus;
    statusLabel: string;
    createdAt: string | null;
    updatedAt: string | null;
}

export interface LinkedItem {
    type: string;
    label: string;
    url: string | null;
}

export const ticketStatusTones: Record<TicketStatus, string> = {
    open: 'bg-warning-bg text-warning-text',
    answered: 'bg-brand-50 text-brand-700',
    closed: 'bg-neutral-100 text-neutral-700',
};
