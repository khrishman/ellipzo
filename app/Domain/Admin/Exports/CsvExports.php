<?php

declare(strict_types=1);

namespace App\Domain\Admin\Exports;

use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Staff CSV downloads. Each export names the permission it needs, its
 * columns, and a query limited to a created_at range; rows are read in
 * chunks so a large table never sits in memory. Amounts are USD decimal
 * strings (or the deposit's own currency in minor units where noted).
 *
 * Text that a spreadsheet would run as a formula (starting with =, +, -,
 *
 * @, a tab or a carriage return) is prefixed with an apostrophe. Payout
 * numbers and wallet addresses are left out on purpose.
 */
final class CsvExports
{
    public const int MAX_ROWS = 50_000;

    /**
     * @return array<string, array{label: string, description: string, permission: string}>
     */
    public static function catalog(): array
    {
        return [
            'users' => ['label' => 'Users', 'description' => 'Every account with its country, status and sign-up date.', 'permission' => 'users.view'],
            'campaigns' => ['label' => 'Campaigns', 'description' => 'Campaigns with reward, fee, slots, budget and spend.', 'permission' => 'campaigns.moderate'],
            'ledger' => ['label' => 'Ledger entries', 'description' => 'One row per ledger entry, with its transaction and account.', 'permission' => 'ledger.view'],
            'withdrawals' => ['label' => 'Payouts', 'description' => 'Payout requests and where each stands. Payout numbers are left out.', 'permission' => 'withdrawals.review'],
            'deposits' => ['label' => 'Deposits', 'description' => 'Deposits with method, amount, status and credited USD.', 'permission' => 'deposits.review'],
        ];
    }

    public static function exists(string $type): bool
    {
        return array_key_exists($type, self::catalog());
    }

    /**
     * Writes the CSV to $out. Returns the number of data rows written.
     *
     * @param  resource  $out
     */
    public function write(string $type, ?Carbon $from, ?Carbon $to, $out): int
    {
        [$header, $query, $map, $dateColumn] = $this->definition($type);

        if ($from !== null) {
            $query->where($dateColumn, '>=', $from);
        }

        if ($to !== null) {
            $query->where($dateColumn, '<', $to);
        }

        fputcsv($out, $header, escape: '');
        $written = 0;

        foreach ($query->limit(self::MAX_ROWS)->lazy(1000) as $row) {
            fputcsv($out, array_map(self::cell(...), $map($row)), escape: '');
            $written++;
        }

        return $written;
    }

    /**
     * @return array{0: list<string>, 1: Builder, 2: Closure(object): list<mixed>, 3: string}
     */
    private function definition(string $type): array
    {
        return match ($type) {
            'users' => [
                ['user_id', 'name', 'email', 'username', 'country', 'account_status', 'email_verified', 'created_at'],
                DB::table('users')
                    ->leftJoin('user_profiles', 'user_profiles.user_id', '=', 'users.id')
                    ->select('users.id', 'users.name', 'users.email', 'user_profiles.username', 'user_profiles.country_code', 'users.account_status', 'users.email_verified_at', 'users.created_at')
                    ->orderBy('users.id'),
                fn (object $r): array => [$r->id, $r->name, $r->email, $r->username, $r->country_code, $r->account_status, $r->email_verified_at !== null ? 'yes' : 'no', self::date($r->created_at)],
                'users.created_at',
            ],
            'campaigns' => [
                ['campaign_id', 'advertiser_id', 'title', 'status', 'reward_usd', 'fee_per_task_usd', 'fee_mode', 'slots', 'slots_claimed', 'approved', 'budget_usd', 'created_at', 'activated_at', 'finished_at'],
                DB::table('campaigns')
                    ->select('id', 'advertiser_id', 'title', 'status', 'reward_atomic', 'platform_fee_atomic', 'platform_fee_mode', 'slots', 'slots_claimed', 'approved_count', 'budget_atomic', 'created_at', 'activated_at', 'finished_at')
                    ->orderBy('id'),
                fn (object $r): array => [$r->id, $r->advertiser_id, $r->title, $r->status, self::usd($r->reward_atomic), self::usd($r->platform_fee_atomic), $r->platform_fee_mode, $r->slots, $r->slots_claimed, $r->approved_count, self::usd($r->budget_atomic), self::date($r->created_at), self::date($r->activated_at), self::date($r->finished_at)],
                'created_at',
            ],
            'ledger' => [
                ['transaction_id', 'created_at', 'type', 'business_reference', 'description', 'account_type', 'account_user_id', 'entry_type', 'amount_usd', 'related_type', 'related_id'],
                DB::table('ledger_entries')
                    ->join('ledger_transactions', 'ledger_transactions.id', '=', 'ledger_entries.ledger_transaction_id')
                    ->join('wallet_accounts', 'wallet_accounts.id', '=', 'ledger_entries.wallet_account_id')
                    ->select('ledger_entries.id', 'ledger_transactions.id as transaction_id', 'ledger_transactions.created_at', 'ledger_transactions.type', 'ledger_transactions.business_reference', 'ledger_transactions.description', 'wallet_accounts.account_type', 'wallet_accounts.user_id', 'ledger_entries.entry_type', 'ledger_entries.amount_atomic', 'ledger_transactions.related_entity_type', 'ledger_transactions.related_entity_id')
                    ->orderBy('ledger_entries.id'),
                fn (object $r): array => [$r->transaction_id, self::date($r->created_at), $r->type, $r->business_reference, $r->description, $r->account_type, $r->user_id, $r->entry_type, self::usd($r->amount_atomic), $r->related_entity_type, $r->related_entity_id],
                'ledger_transactions.created_at',
            ],
            'withdrawals' => [
                ['payout_id', 'user_id', 'method', 'network', 'amount_usd', 'fee_usd', 'status', 'external_reference', 'created_at', 'paid_at', 'rejected_at', 'cancelled_at'],
                DB::table('withdrawal_requests')
                    ->select('id', 'user_id', 'payout_method', 'payout_network', 'amount_atomic', 'fee_atomic', 'status', 'external_reference', 'created_at', 'paid_at', 'rejected_at', 'cancelled_at')
                    ->orderBy('id'),
                fn (object $r): array => [$r->id, $r->user_id, $r->payout_method, $r->payout_network, self::usd($r->amount_atomic), self::usd($r->fee_atomic), $r->status, $r->external_reference, self::date($r->created_at), self::date($r->paid_at), self::date($r->rejected_at), self::date($r->cancelled_at)],
                'created_at',
            ],
            'deposits' => [
                ['deposit_id', 'user_id', 'method', 'mode', 'network', 'amount_minor', 'currency', 'status', 'credited_usd', 'external_reference', 'created_at', 'approved_at', 'rejected_at'],
                DB::table('deposit_requests')
                    ->select('id', 'user_id', 'deposit_method', 'deposit_mode', 'network', 'amount_minor', 'currency', 'status', 'credited_amount_atomic', 'external_reference', 'created_at', 'approved_at', 'rejected_at')
                    ->orderBy('id'),
                fn (object $r): array => [$r->id, $r->user_id, $r->deposit_method, $r->deposit_mode, $r->network, $r->amount_minor, $r->currency, $r->status, $r->credited_amount_atomic !== null ? self::usd($r->credited_amount_atomic) : '', $r->external_reference, self::date($r->created_at), self::date($r->approved_at), self::date($r->rejected_at)],
                'created_at',
            ],
        };
    }

    private static function usd(mixed $atomic): string
    {
        return Money::fromAtomic((int) $atomic, Currency::USD)->toDecimalString();
    }

    private static function date(mixed $value): string
    {
        return $value === null ? '' : Carbon::parse((string) $value)->utc()->toIso8601String();
    }

    public static function cell(mixed $value): string
    {
        $value = $value === null ? '' : (string) $value;

        return $value !== '' && ! is_numeric($value) && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
