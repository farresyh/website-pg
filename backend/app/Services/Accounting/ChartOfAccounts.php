<?php

namespace App\Services\Accounting;

use App\Models\AccountCodeOverride;
use App\Models\CashAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-083 2026-12-09 addendum, decisions 8 and 9: the accounts the close
 * journal posts to. Fixed in code, because each needs a posting rule in
 * `CloseJournal`; never added or deleted from the panel. Two accounts are
 * one per instance, keyed `bank.{cash_account_id}` and
 * `director_loan.{director}`. A split keeps the retired key, so a frozen
 * journal still resolves.
 *
 * Codes and names are labels, resolved when something is drawn: a frozen
 * journal stores keys only, so renaming never changes an amount (decision 5).
 */
final class ChartOfAccounts
{
    public const ASSET = 'asset';

    public const LIABILITY = 'liability';

    public const EQUITY = 'equity';

    public const INCOME = 'income';

    public const COST_OF_SALES = 'cost_of_sales';

    public const EXPENSE = 'expense';

    /** Where `CloseJournal` posts the change in the gap. */
    public const SUSPENSE = 'reconciliation_difference';

    /** key => [type, default code, default name]. Codes are plain numbers by type; the accountant's own are set from the panel. */
    public const ACCOUNTS = [
        'bank' => [self::ASSET, '1000', 'Bank'],
        'payments_in_transit' => [self::ASSET, '1100', 'Payments in transit'],
        'supplier_prepaid' => [self::ASSET, '1200', 'Supplier prepaid'],
        'prepaid_kol_fees' => [self::ASSET, '1300', 'Prepaid KOL fees'],
        'pekanclip_receivable' => [self::ASSET, '1400', 'PekanClip receivable'],

        'reseller_purchase_balance' => [self::LIABILITY, '2000', 'Reseller Purchase Balance'],
        'orders_paid_undelivered' => [self::LIABILITY, '2100', 'Orders paid, not delivered'],
        'customer_vouchers' => [self::LIABILITY, '2200', 'Customer vouchers'],
        'affiliate_earnings_payable' => [self::LIABILITY, '2300', 'Affiliate earnings payable'],
        'affiliate_withdrawals_unpaid' => [self::LIABILITY, '2310', 'Affiliate withdrawals approved, unpaid'],
        'reseller_rebates_payable' => [self::LIABILITY, '2400', 'Reseller rebates payable'],
        'supplier_payable' => [self::LIABILITY, '2500', 'Supplier payable (pay-after)'],
        'kol_fees_payable' => [self::LIABILITY, '2600', 'KOL fees payable'],
        'pekanclip_fees_payable' => [self::LIABILITY, '2610', 'PekanClip fees payable'],
        'director_loan' => [self::LIABILITY, '2900', 'Director loan'],
        // 2026-12-29 second addendum: a difference nobody has explained is a question, never profit. A shortage reads negative.
        self::SUSPENSE => [self::LIABILITY, '2990', 'Unexplained difference (suspense)'],

        'share_capital' => [self::EQUITY, '3000', 'Share capital'],
        'retained_earnings' => [self::EQUITY, '3100', 'Retained earnings'],
        'distributions' => [self::EQUITY, '3200', 'Distributions'],

        'sales' => [self::INCOME, '4000', 'Sales (gross)'],
        'kol_promo_discounts' => [self::INCOME, '4010', 'Promo discounts'],
        'marketing_voucher_incentives' => [self::INCOME, '4020', 'Customer incentives – marketing vouchers'],
        'reseller_rebates' => [self::INCOME, '4030', 'Reseller rebates'],
        'membership_revenue' => [self::INCOME, '4100', 'Membership revenue'],
        'breakage' => [self::INCOME, '4200', 'Voucher and rebate breakage'],
        'affiliate_tier_fees' => [self::INCOME, '4300', 'Affiliate tier fees'],

        'supplier_cost' => [self::COST_OF_SALES, '5000', 'Supplier cost'],
        'supplier_balance_corrections' => [self::COST_OF_SALES, '5100', 'Supplier balance corrections'],

        'payment_processing' => [self::EXPENSE, '6000', 'Payment processing (net)'],
        'bank_charges' => [self::EXPENSE, '6010', 'Bank charges'],
        // ADR-154 decision 15: realised exchange differences on foreign charges (MPERS 30.10).
        'foreign_exchange' => [self::EXPENSE, '6020', 'Foreign exchange (net)'],
        'affiliate_commission' => [self::EXPENSE, '6100', 'Affiliate commission'],
        'advertising_kol' => [self::EXPENSE, '6200', 'Advertising – KOL'],
        'advertising_pekanclip' => [self::EXPENSE, '6210', 'Advertising – PekanClip'],
        'advertising_other' => [self::EXPENSE, '6220', 'Advertising – other'],
        'software' => [self::EXPENSE, '6300', 'Software and tools'],
        'professional_fees' => [self::EXPENSE, '6400', 'Professional fees'],
        'salary' => [self::EXPENSE, '6500', 'Salary'],
        'other_expenses' => [self::EXPENSE, '6900', 'Other'],
    ];

    /** `bank.2` → `bank`; throws on a key no account owns. */
    public static function base(string $key): string
    {
        $base = explode('.', $key, 2)[0];
        if (! isset(self::ACCOUNTS[$base])) {
            throw new \LogicException("Unknown account key {$key}.");
        }

        return $base;
    }

    public static function type(string $key): string
    {
        return self::ACCOUNTS[self::base($key)][0];
    }

    /** Asset, liability and equity accounts carry a balance from month to month; the rest are the month's profit and loss. */
    public static function isBalanceSheet(string $key): bool
    {
        return in_array(self::type($key), [self::ASSET, self::LIABILITY, self::EQUITY], true);
    }

    /** SQL Account's limit on an account code. */
    public const CODE_MAX = 10;

    /**
     * Every account a journal can post to, with its code and name now: the
     * fixed accounts, one Bank per cash account (inactive ones too, since an
     * earlier journal may hold them) and one loan per director.
     *
     * @return list<array{key: string, type: string, code: string, name: string, default_code: string, default_name: string}>
     */
    public function accounts(): array
    {
        $defaults = [];
        foreach (self::ACCOUNTS as $key => [$type, $code, $name]) {
            if ($key === 'bank') {
                foreach (CashAccount::query()->orderBy('id')->get(['id', 'name']) as $account) {
                    $defaults["bank.{$account->id}"] = [$type, "{$code}-{$account->id}", "Bank – {$account->name}"];
                }
            } elseif ($key === 'director_loan') {
                foreach (PaidFrom::directors() as $director) {
                    $defaults["director_loan.{$director->value}"] = [$type, $code.'-'.strtoupper(substr($director->value, 0, 3)), 'Director loan – '.ucfirst($director->value)];
                }
            } else {
                $defaults[$key] = [$type, $code, $name];
            }
        }
        $overrides = AccountCodeOverride::query()->get()->keyBy('account_key');

        return array_map(fn (string $key, array $d) => [
            'key' => $key,
            'type' => $d[0],
            'code' => $overrides[$key]->code ?? $d[1],
            'name' => $overrides[$key]->name ?? $d[2],
            'default_code' => $d[1],
            'default_name' => $d[2],
        ], array_keys($defaults), $defaults);
    }

    /**
     * Decision 8: new codes and names for some accounts. Every code stays
     * non-empty, at most 10 characters and unique (ignoring case) across all
     * accounts; an account set back to its defaults loses its override.
     *
     * @param  list<array{key: string, code: string, name: string}>  $changes
     */
    public function save(array $changes, int $adminUserId): void
    {
        DB::transaction(function () use ($changes, $adminUserId) {
            AccountCodeOverride::query()->lockForUpdate()->get();
            $accounts = collect($this->accounts())->keyBy('key');

            foreach ($changes as $i => $change) {
                if (! $accounts->has($change['key'])) {
                    throw ValidationException::withMessages(["accounts.{$i}.key" => ['There is no such account.']]);
                }
                $accounts[$change['key']] = [...$accounts[$change['key']], 'code' => trim($change['code']), 'name' => trim($change['name'])];
            }

            $seen = [];
            foreach ($changes as $i => $change) {
                $code = trim($change['code']);
                if ($code === '' || mb_strlen($code) > self::CODE_MAX) {
                    throw ValidationException::withMessages(["accounts.{$i}.code" => ['A code is 1 to '.self::CODE_MAX.' characters.']]);
                }
                if (trim($change['name']) === '') {
                    throw ValidationException::withMessages(["accounts.{$i}.name" => ['An account needs a name.']]);
                }
            }
            foreach ($accounts as $account) {
                $seen[strtoupper($account['code'])][] = $account['name'];
            }
            foreach ($changes as $i => $change) {
                $others = $seen[strtoupper(trim($change['code']))];
                if (count($others) > 1) {
                    throw ValidationException::withMessages(["accounts.{$i}.code" => ['Code '.trim($change['code']).' is used by more than one account: '.implode(', ', $others).'.']]);
                }
            }

            foreach ($changes as $change) {
                $account = $accounts[$change['key']];
                if ($account['code'] === $account['default_code'] && $account['name'] === $account['default_name']) {
                    AccountCodeOverride::query()->where('account_key', $change['key'])->delete();
                } else {
                    AccountCodeOverride::query()->updateOrCreate(['account_key' => $change['key']], ['code' => $account['code'], 'name' => $account['name'], 'updated_by' => $adminUserId]);
                }
            }
        });
    }
}
