export interface MoneyAmount {
    atomic: string;
    formatted: string;
    currency: string;
}

export type CampaignStatus = 'draft' | 'pending_review' | 'active' | 'paused' | 'finished';
export type SubmissionStatus = 'pending' | 'approved' | 'rejected' | 'revision_requested';

export interface ProofImage {
    id: string;
    url: string;
}

export interface CampaignSummary {
    id: string;
    title: string;
    status: CampaignStatus;
    statusLabel: string;
    reward: MoneyAmount;
    workerReward: MoneyAmount;
    platformFee: MoneyAmount;
    platformFeePercent: string;
    platformFeeMode: 'on_top' | 'from_reward';
    costPerTask: MoneyAmount;
    budget: MoneyAmount;
    spent: MoneyAmount;
    slots: number;
    slotsClaimed: number;
    approvedCount: number;
    pendingCount: number;
    startsAt: string | null;
    endsAt: string | null;
    createdAt: string | null;
}

export interface CampaignDetail extends CampaignSummary {
    instructions: string;
    proofInstructions: string;
    taskUrl: string | null;
    reviewDays: number;
    proofImagesRequired: number;
    countries: { code: string; name: string }[];
    reviewNote: string | null;
    submittedAt: string | null;
    activatedAt: string | null;
    finishedAt: string | null;
}

export interface TaskItem {
    id: string;
    title: string;
    reward: MoneyAmount;
    slotsLeft: number;
    endsAt: string | null;
    instructions?: string;
    proofInstructions?: string;
    taskUrl?: string | null;
    reviewDays?: number;
    proofImagesRequired?: number;
}

export interface WorkerSubmission {
    id: string;
    campaignId: string;
    campaignTitle: string;
    status: SubmissionStatus;
    statusLabel: string;
    reward: MoneyAmount;
    submittedAt: string | null;
    reviewedAt: string | null;
    availableAt: string | null;
    isAvailable: boolean;
    rejectionReason: string | null;
    reviewDueAt: string | null;
    autoApproved: boolean;
    revisionNote: string | null;
    revisionDueAt: string | null;
    canResubmit: boolean;
    images: ProofImage[];
}

export interface ReviewSubmission {
    id: string;
    campaignId: string;
    campaignTitle: string;
    status: SubmissionStatus;
    statusLabel: string;
    reward: MoneyAmount;
    platformFee: MoneyAmount;
    proofText: string;
    proofUrl: string | null;
    worker: { username: string | null; name: string | null; email: string | null };
    submittedAt: string | null;
    reviewedAt: string | null;
    rejectionReason: string | null;
    reviewDueAt: string | null;
    autoApproved: boolean;
    revisionNote: string | null;
    revisionDueAt: string | null;
    resubmittedAt: string | null;
    images: ProofImage[];
    canReview: boolean;
    canRevise: boolean;
}
