export interface RiskPerson {
    id: number;
    name: string;
    email: string;
    status: string;
}

export interface RiskFlagRow {
    id: number;
    userId: number;
    user: RiskPerson | null;
    kind: string;
    kindLabel: string;
    status: 'open' | 'cleared' | 'confirmed';
    statusLabel: string;
    summary: string;
    linkedCount: number;
    holdsWithdrawals: boolean;
    ipAddress: string | null;
    detectedAt: string;
    lastSeenAt: string;
    reviewedBy: string | null;
    reviewedAt: string | null;
    reviewNote: string | null;
}

export interface RiskChecks {
    recording: boolean;
    proxy: string;
    geoip: string;
    holdsFor: string[];
    retentionDays: number;
}

export const flagTone: Record<string, string> = { open: 'pending', cleared: 'approved', confirmed: 'rejected' };

export function driverLabel(driver: string): string {
    if (driver === 'off' || driver === '') return 'off';
    if (driver === 'local') return 'on (local IP list)';
    if (driver === 'header') return 'on (CDN header)';
    if (driver === 'database') return 'on (local IP database)';
    return 'on (provider)';
}
