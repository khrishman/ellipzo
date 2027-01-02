import { Head, Link, useForm } from '@inertiajs/react';
import { type FormEvent, type ReactElement, type ReactNode, useState } from 'react';

import { AuditTable } from '@/components/domain/admin-widgets';
import { inputClass, roleLabel } from '@/lib/admin';
import { StatusPill } from '@/components/domain/status-pill';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AdminLayout from '@/layouts/admin-layout';
import { formatDate, formatMoney } from '@/lib/format';
import type { AuditRow, BalanceRow, Option } from '@/types/admin';
import type { MoneyAmount } from '@/types/campaigns';

interface UserDetail {
    id: number;
    name: string;
    email: string;
    username: string | null;
    countryCode: string | null;
    countryName: string | null;
    status: string;
    statusLabel: string;
    role: string | null;
    emailVerified: boolean;
    emailVerifiedAt: string | null;
    joinedAt: string | null;
    referralCode: string | null;
    signInMethods: string[];
    isSelf: boolean;
}

interface LedgerRow {
    id: string;
    typeLabel: string;
    description: string;
    createdAt: string | null;
    entries: { accountLabel: string; sign: '+' | '-'; amount: MoneyAmount }[];
}

interface ItemRow {
    id: string;
    status: string;
    statusLabel: string;
    createdAt: string | null;
}

interface WithdrawalRow extends ItemRow {
    methodLabel: string;
    amount: MoneyAmount;
}

interface DepositRow extends ItemRow {
    methodLabel: string;
    amount: string;
    currency: string;
    credited: MoneyAmount | null;
}

interface CampaignRow extends ItemRow {
    title: string;
    budget: MoneyAmount;
}

interface SubmissionRow extends ItemRow {
    campaignId: string;
    campaignTitle: string | null;
    reward: MoneyAmount;
}

interface TicketRow extends ItemRow {
    subject: string;
}

export interface AdminUserShowProps {
    user: UserDetail;
    balances: BalanceRow[];
    transactions: LedgerRow[] | null;
    withdrawals: WithdrawalRow[];
    deposits: DepositRow[];
    campaigns: CampaignRow[];
    submissions: SubmissionRow[];
    referral: { referredBy: { id: number; name: string; email: string } | null; referredCount: number; commissionEarned: MoneyAmount };
    tickets: TicketRow[];
    audit: AuditRow[] | null;
    statusOptions: Option[];
    adjustableAccounts: Option[];
    can: {
        changeStatus: boolean;
        adjustBalance: boolean;
        viewLedger: boolean;
        moderateCampaigns: boolean;
        viewSupport: boolean;
        manageStaff: boolean;
    };
    /** Present only for staff with risk.review. */
    risk?: { openFlags: number } | null;
}

const statusTone: Record<string, string> = { active: 'active', limited: 'pending', suspended: 'rejected', closed: 'ended' };

function Section({ title, children, empty }: { title: string; children: ReactNode; empty?: boolean }) {
    return (
        <section className="space-y-3">
            <h2 className="text-h3 text-neutral-900">{title}</h2>
            {empty ? <p className="text-body-sm text-neutral-500">Nothing yet.</p> : children}
        </section>
    );
}

/** One key per open form, so a double click replays the same adjustment instead of posting it twice. */
function newKey(): string {
    return crypto.randomUUID();
}

function StatusForm({ user, options }: { user: UserDetail; options: Option[] }) {
    const [confirming, setConfirming] = useState(false);
    const [done, setDone] = useState(false);
    const form = useForm({ status: options[0]?.value ?? '', reason: '' });
    const { data, setData, post, processing, reset } = form;
    // Server-side errors can arrive under keys outside the form fields (e.g. 'email' for a self-change).
    const errors = form.errors as Partial<Record<string, string>>;
    const chosen = options.find((option) => option.value === data.status);

    function submit(event: FormEvent) {
        event.preventDefault();
        if (data.status && data.reason.trim().length >= 10) {
            setConfirming(true);
        }
    }

    function confirm() {
        post(`/admin/users/${user.id}/status`, {
            preserveScroll: true,
            onSuccess: () => {
                reset('reason');
                setConfirming(false);
                setDone(true);
            },
            onError: () => setConfirming(false),
        });
    }

    return (
        <form onSubmit={submit} className="space-y-4 rounded-lg border border-neutral-200 bg-white p-5">
            <div>
                <h3 className="text-h4 text-neutral-900">Change account status</h3>
                <p className="text-body-sm mt-1 text-neutral-600">
                    Limited accounts can still sign in. Suspended and closed accounts are signed out and blocked straight away.
                </p>
            </div>
            {done && <p className="text-body-sm text-status-success-text">Status updated.</p>}
            <div>
                <label htmlFor="new-status" className="text-label block text-neutral-700">
                    New status
                </label>
                <select id="new-status" value={data.status} onChange={(e) => setData('status', e.target.value)} className={inputClass}>
                    {options.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
                {errors.status && <p className="text-body-sm mt-1.5 text-danger-text">{errors.status}</p>}
            </div>
            <div>
                <label htmlFor="status-reason" className="text-label block text-neutral-700">
                    Reason (staff only)
                </label>
                <textarea
                    id="status-reason"
                    rows={2}
                    minLength={10}
                    required
                    value={data.reason}
                    onChange={(e) => setData('reason', e.target.value)}
                    className={inputClass}
                />
                {errors.reason && <p className="text-body-sm mt-1.5 text-danger-text">{errors.reason}</p>}
                {errors.email && <p className="text-body-sm mt-1.5 text-danger-text">{errors.email}</p>}
            </div>
            <Button type="submit" disabled={processing || data.reason.trim().length < 10}>
                Change status
            </Button>

            <Dialog open={confirming} onOpenChange={setConfirming}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Change status to {chosen?.label}?</DialogTitle>
                        <DialogDescription>
                            {user.name}'s account goes from {user.statusLabel} to {chosen?.label}. This takes effect now and is recorded in the audit
                            log.
                        </DialogDescription>
                    </DialogHeader>
                    <p className="text-body-sm text-neutral-600">Reason: {data.reason}</p>
                    <DialogFooter>
                        <Button type="button" variant="secondary" onClick={() => setConfirming(false)}>
                            Cancel
                        </Button>
                        <Button type="button" variant={data.status === 'active' ? 'primary' : 'danger'} onClick={confirm} disabled={processing}>
                            Confirm change
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </form>
    );
}

function AdjustForm({ user, accounts }: { user: UserDetail; accounts: Option[] }) {
    const [confirming, setConfirming] = useState(false);
    const [done, setDone] = useState(false);
    const form = useForm({
        account: accounts[0]?.value ?? '',
        direction: 'increase',
        amount: '',
        reason: '',
        description: '',
        idempotency_key: newKey(),
    });
    const { data, setData, post, processing, reset } = form;
    // 'adjustment' carries form-wide errors from the server.
    const errors = form.errors as Partial<Record<string, string>>;
    const accountLabel = accounts.find((option) => option.value === data.account)?.label ?? '';
    const ready = data.amount.trim() !== '' && data.reason.trim().length >= 10;

    function submit(event: FormEvent) {
        event.preventDefault();
        if (ready) {
            setConfirming(true);
        }
    }

    function confirm() {
        post(`/admin/users/${user.id}/adjust-balance`, {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                setData('idempotency_key', newKey());
                setConfirming(false);
                setDone(true);
            },
            onError: () => setConfirming(false),
        });
    }

    return (
        <form onSubmit={submit} className="space-y-4 rounded-lg border border-neutral-200 bg-white p-5">
            <div>
                <h3 className="text-h4 text-neutral-900">Adjust balance</h3>
                <p className="text-body-sm mt-1 text-neutral-600">
                    Posts a correction through the ledger against Ellipzo's suspense account. It can't be edited afterwards, only corrected with
                    another adjustment.
                </p>
            </div>
            {done && <p className="text-body-sm text-status-success-text">Adjustment posted.</p>}
            {errors.adjustment && <p className="text-body-sm text-danger-text">{errors.adjustment}</p>}
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div>
                    <label htmlFor="adjust-account" className="text-label block text-neutral-700">
                        Balance
                    </label>
                    <select id="adjust-account" value={data.account} onChange={(e) => setData('account', e.target.value)} className={inputClass}>
                        {accounts.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                </div>
                <div>
                    <label htmlFor="adjust-direction" className="text-label block text-neutral-700">
                        Direction
                    </label>
                    <select
                        id="adjust-direction"
                        value={data.direction}
                        onChange={(e) => setData('direction', e.target.value)}
                        className={inputClass}
                    >
                        <option value="increase">Add money</option>
                        <option value="decrease">Remove money</option>
                    </select>
                </div>
                <div>
                    <label htmlFor="adjust-amount" className="text-label block text-neutral-700">
                        Amount (USD)
                    </label>
                    <input
                        id="adjust-amount"
                        inputMode="decimal"
                        placeholder="5.00"
                        value={data.amount}
                        onChange={(e) => setData('amount', e.target.value)}
                        className={inputClass}
                    />
                    {errors.amount && <p className="text-body-sm mt-1.5 text-danger-text">{errors.amount}</p>}
                </div>
            </div>
            <div>
                <label htmlFor="adjust-reason" className="text-label block text-neutral-700">
                    Reason (staff only)
                </label>
                <input id="adjust-reason" value={data.reason} onChange={(e) => setData('reason', e.target.value)} className={inputClass} />
                {errors.reason && <p className="text-body-sm mt-1.5 text-danger-text">{errors.reason}</p>}
            </div>
            <div>
                <label htmlFor="adjust-description" className="text-label block text-neutral-700">
                    Note the user sees (optional)
                </label>
                <input
                    id="adjust-description"
                    placeholder="Administrative balance adjustment"
                    value={data.description}
                    onChange={(e) => setData('description', e.target.value)}
                    className={inputClass}
                />
                {errors.description && <p className="text-body-sm mt-1.5 text-danger-text">{errors.description}</p>}
            </div>
            <Button type="submit" disabled={processing || !ready}>
                Review adjustment
            </Button>

            <Dialog open={confirming} onOpenChange={setConfirming}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {data.direction === 'increase' ? 'Add' : 'Remove'} ${data.amount} {data.direction === 'increase' ? 'to' : 'from'}{' '}
                            {accountLabel}?
                        </DialogTitle>
                        <DialogDescription>This changes {user.name}'s balance now and is recorded in the ledger and the audit log.</DialogDescription>
                    </DialogHeader>
                    <p className="text-body-sm text-neutral-600">Reason: {data.reason}</p>
                    <DialogFooter>
                        <Button type="button" variant="secondary" onClick={() => setConfirming(false)}>
                            Cancel
                        </Button>
                        <Button type="button" onClick={confirm} disabled={processing}>
                            Post adjustment
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </form>
    );
}

function Table({ headers, children }: { headers: string[]; children: ReactNode }) {
    return (
        <div className="overflow-x-auto rounded-lg border border-neutral-200 bg-white">
            <table className="w-full text-left text-sm">
                <thead className="border-b border-neutral-200 bg-neutral-50">
                    <tr>
                        {headers.map((header) => (
                            <th key={header} className="px-4 py-2 font-medium text-neutral-500">
                                {header}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>{children}</tbody>
            </table>
        </div>
    );
}

const cell = 'px-4 py-2 text-neutral-600';
const row = 'border-b border-neutral-100 align-top last:border-0';

export default function AdminUserShow(props: AdminUserShowProps) {
    const {
        user,
        balances,
        transactions,
        withdrawals,
        deposits,
        campaigns,
        submissions,
        referral,
        tickets,
        audit,
        statusOptions,
        adjustableAccounts,
        can,
        risk,
    } = props;

    return (
        <>
            <Head title={user.name} />
            <div className="space-y-8">
                <div className="space-y-3">
                    <Link href="/admin/users" className="focus-ring text-body-sm text-brand-700 hover:underline">
                        ← All users
                    </Link>
                    <div className="flex flex-wrap items-center gap-3">
                        <h1 className="text-h1 text-neutral-900">{user.name}</h1>
                        <StatusPill status={statusTone[user.status] ?? user.status} label={user.statusLabel} />
                        {user.role && (
                            <span className="text-caption rounded-full bg-brand-50 px-2 py-0.5 font-medium text-brand-700">
                                {roleLabel(user.role)}
                            </span>
                        )}
                    </div>
                    <dl className="text-body-sm grid grid-cols-1 gap-x-6 gap-y-2 text-neutral-600 sm:grid-cols-2 lg:grid-cols-3">
                        <div>
                            <dt className="inline text-neutral-500">Email: </dt>
                            <dd className="inline">
                                {user.email} {user.emailVerified ? '(verified)' : '(not verified)'}
                            </dd>
                        </div>
                        <div>
                            <dt className="inline text-neutral-500">User ID: </dt>
                            <dd className="inline">{user.id}</dd>
                        </div>
                        <div>
                            <dt className="inline text-neutral-500">Username: </dt>
                            <dd className="inline">{user.username ?? 'Not set'}</dd>
                        </div>
                        <div>
                            <dt className="inline text-neutral-500">Country: </dt>
                            <dd className="inline">{user.countryName ? `${user.countryName} (${user.countryCode})` : 'Not set'}</dd>
                        </div>
                        <div>
                            <dt className="inline text-neutral-500">Joined: </dt>
                            <dd className="inline">{formatDate(user.joinedAt)}</dd>
                        </div>
                        <div>
                            <dt className="inline text-neutral-500">Signs in with: </dt>
                            <dd className="inline">{user.signInMethods.join(', ') || 'Unknown'}</dd>
                        </div>
                        <div>
                            <dt className="inline text-neutral-500">Referral code: </dt>
                            <dd className="inline">{user.referralCode ?? 'None yet'}</dd>
                        </div>
                    </dl>
                    {risk && (
                        <Link
                            href={`/admin/risk/users/${user.id}`}
                            className={
                                risk.openFlags > 0
                                    ? 'focus-ring text-body-sm block rounded-md border border-warning-border bg-warning-bg p-3 text-warning-text hover:underline'
                                    : 'focus-ring text-body-sm inline-block text-brand-700 hover:underline'
                            }
                        >
                            {risk.openFlags > 0
                                ? `${risk.openFlags} fraud ${risk.openFlags === 1 ? 'flag needs' : 'flags need'} review. Open the Risk page →`
                                : 'Fraud checks for this account →'}
                        </Link>
                    )}
                    {can.manageStaff && !user.isSelf && (
                        <Link href="/admin/staff-access" className="focus-ring text-body-sm inline-block text-brand-700 hover:underline">
                            Change staff role →
                        </Link>
                    )}
                </div>

                <Section title="Balances">
                    <dl className="grid grid-cols-2 gap-4 lg:grid-cols-5">
                        {balances.map((balance) => (
                            <div key={balance.accountType} className="rounded-lg border border-neutral-200 bg-white p-4">
                                <dt className="text-body-sm text-neutral-500">{balance.label}</dt>
                                <dd className="text-h4 mt-1 text-neutral-900 tabular-nums">{formatMoney(balance.amount)}</dd>
                            </div>
                        ))}
                    </dl>
                </Section>

                {user.isSelf && (
                    <p className="text-body-sm text-neutral-500">This is your own account, so status changes and adjustments are turned off.</p>
                )}

                {(can.changeStatus || can.adjustBalance) && (
                    <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
                        {can.changeStatus && statusOptions.length > 0 && <StatusForm user={user} options={statusOptions} />}
                        {can.adjustBalance && <AdjustForm user={user} accounts={adjustableAccounts} />}
                    </div>
                )}

                {transactions && (
                    <Section title="Recent ledger activity" empty={transactions.length === 0}>
                        <Table headers={['When', 'Type', 'Change', 'Transaction']}>
                            {transactions.map((tx) => (
                                <tr key={tx.id} className={row}>
                                    <td className={`${cell} whitespace-nowrap`}>{formatDate(tx.createdAt)}</td>
                                    <td className={cell}>
                                        <span className="text-neutral-900">{tx.typeLabel}</span>
                                        <span className="text-caption block text-neutral-500">{tx.description}</span>
                                    </td>
                                    <td className={cell}>
                                        <ul>
                                            {tx.entries.map((entry, index) => (
                                                <li key={index} className="tabular-nums">
                                                    {entry.accountLabel}: {entry.sign}
                                                    {formatMoney(entry.amount)}
                                                </li>
                                            ))}
                                        </ul>
                                    </td>
                                    <td className={cell}>
                                        <Link href={`/admin/ledger/${tx.id}`} className="focus-ring text-brand-700 hover:underline">
                                            Open
                                        </Link>
                                    </td>
                                </tr>
                            ))}
                        </Table>
                    </Section>
                )}

                <Section title="Payouts" empty={withdrawals.length === 0}>
                    <Table headers={['When', 'Method', 'Amount', 'Status']}>
                        {withdrawals.map((w) => (
                            <tr key={w.id} className={row}>
                                <td className={`${cell} whitespace-nowrap`}>{formatDate(w.createdAt)}</td>
                                <td className={cell}>{w.methodLabel}</td>
                                <td className={`${cell} tabular-nums`}>{formatMoney(w.amount)}</td>
                                <td className={cell}>{w.statusLabel}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>

                <Section title="Deposits" empty={deposits.length === 0}>
                    <Table headers={['When', 'Method', 'Amount', 'Credited', 'Status']}>
                        {deposits.map((d) => (
                            <tr key={d.id} className={row}>
                                <td className={`${cell} whitespace-nowrap`}>{formatDate(d.createdAt)}</td>
                                <td className={cell}>{d.methodLabel}</td>
                                <td className={`${cell} tabular-nums`}>
                                    {d.amount} {d.currency}
                                </td>
                                <td className={`${cell} tabular-nums`}>{d.credited ? formatMoney(d.credited) : '-'}</td>
                                <td className={cell}>{d.statusLabel}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>

                <Section title="Campaigns" empty={campaigns.length === 0}>
                    <Table headers={['Created', 'Title', 'Budget', 'Status']}>
                        {campaigns.map((c) => (
                            <tr key={c.id} className={row}>
                                <td className={`${cell} whitespace-nowrap`}>{formatDate(c.createdAt)}</td>
                                <td className={cell}>
                                    {can.moderateCampaigns ? (
                                        <Link href={`/admin/campaigns/${c.id}`} className="focus-ring text-brand-700 hover:underline">
                                            {c.title}
                                        </Link>
                                    ) : (
                                        c.title
                                    )}
                                </td>
                                <td className={`${cell} tabular-nums`}>{formatMoney(c.budget)}</td>
                                <td className={cell}>{c.statusLabel}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>

                <Section title="Task proofs" empty={submissions.length === 0}>
                    <Table headers={['Sent', 'Campaign', 'Reward', 'Status']}>
                        {submissions.map((s) => (
                            <tr key={s.id} className={row}>
                                <td className={`${cell} whitespace-nowrap`}>{formatDate(s.createdAt)}</td>
                                <td className={cell}>{s.campaignTitle ?? s.campaignId}</td>
                                <td className={`${cell} tabular-nums`}>{formatMoney(s.reward)}</td>
                                <td className={cell}>{s.statusLabel}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>

                <Section title="Referrals">
                    <dl className="text-body-sm grid grid-cols-1 gap-2 text-neutral-600 sm:grid-cols-3">
                        <div>
                            <dt className="inline text-neutral-500">Invited by: </dt>
                            <dd className="inline">
                                {referral.referredBy ? (
                                    <Link href={`/admin/users/${referral.referredBy.id}`} className="focus-ring text-brand-700 hover:underline">
                                        {referral.referredBy.name}
                                    </Link>
                                ) : (
                                    'Nobody'
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt className="inline text-neutral-500">People invited: </dt>
                            <dd className="inline">{referral.referredCount}</dd>
                        </div>
                        <div>
                            <dt className="inline text-neutral-500">Referral earnings: </dt>
                            <dd className="inline">{formatMoney(referral.commissionEarned)}</dd>
                        </div>
                    </dl>
                </Section>

                <Section title="Support requests" empty={tickets.length === 0}>
                    <Table headers={['Opened', 'Subject', 'Status']}>
                        {tickets.map((t) => (
                            <tr key={t.id} className={row}>
                                <td className={`${cell} whitespace-nowrap`}>{formatDate(t.createdAt)}</td>
                                <td className={cell}>
                                    {can.viewSupport ? (
                                        <Link href={`/admin/support/${t.id}`} className="focus-ring text-brand-700 hover:underline">
                                            {t.subject}
                                        </Link>
                                    ) : (
                                        t.subject
                                    )}
                                </td>
                                <td className={cell}>{t.statusLabel}</td>
                            </tr>
                        ))}
                    </Table>
                </Section>

                {audit && (
                    <Section title="Staff actions on this account">
                        <AuditTable events={audit} emptyText="No staff actions on this account yet." />
                    </Section>
                )}
            </div>
        </>
    );
}

AdminUserShow.layout = (page: ReactElement) => <AdminLayout pageTitle="User">{page as ReactNode}</AdminLayout>;
