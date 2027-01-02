import type { AdvertiserReviewRecord, WorkerLevelRule, WorkerStatsSummary } from '@/types/campaigns';

export function levelRuleText(rule: WorkerLevelRule): string {
    return `Level ${rule.level}: ${rule.approved}+ approved tasks, ${rule.approvalRate}%+ approved`;
}

export function workerStatsText(stats: WorkerStatsSummary): string {
    const rate = stats.approvalRate === null ? 'no reviews yet' : `${stats.approvalRate}% approved`;

    return `Level ${stats.level} · ${stats.approved} approved · ${rate}`;
}

export function advertiserRecordText(record: AdvertiserReviewRecord): string {
    return record.approvalRate === null
        ? 'This advertiser has not reviewed any proof yet.'
        : `This advertiser has approved ${record.approvalRate}% of the ${record.approved + record.rejected} proofs they reviewed.`;
}
