<?php

namespace App\Services\Accounting;

/**
 * ADR-083 2026-12-09 addendum, decisions 8 and 9: the accounts the close
 * journal posts to. Fixed in code, because each needs a posting rule in
 * `CloseJournal`; never added or deleted from the panel. Two accounts are
 * one per instance, keyed `bank.{cash_account_id}` and
 * `director_loan.{director}`. A split keeps the retired key, so a frozen
 * journal still resolves.
 */
final class ChartOfAccounts
{
    public const ASSET = 'asset';

    public const LIABILITY = 'liability';

    public const EQUITY = 'equity';

    public const INCOME = 'income';

    public const COST_OF_SALES = 'cost_of_sales';

    public const EXPENSE = 'expense';

    /** key => [type, default name] */
    public const ACCOUNTS = [
        'bank' => [self::ASSET, 'Bank'],
        'payments_in_transit' => [self::ASSET, 'Payments in transit'],
        'supplier_prepaid' => [self::ASSET, 'Supplier prepaid'],
        'prepaid_kol_fees' => [self::ASSET, 'Prepaid KOL fees'],
        'pekanclip_receivable' => [self::ASSET, 'PekanClip receivable'],

        'reseller_purchase_balance' => [self::LIABILITY, 'Reseller Purchase Balance'],
        'orders_paid_undelivered' => [self::LIABILITY, 'Orders paid, not delivered'],
        'customer_vouchers' => [self::LIABILITY, 'Customer vouchers'],
        'affiliate_earnings_payable' => [self::LIABILITY, 'Affiliate earnings payable'],
        'affiliate_withdrawals_unpaid' => [self::LIABILITY, 'Affiliate withdrawals approved, unpaid'],
        'reseller_rebates_payable' => [self::LIABILITY, 'Reseller rebates payable'],
        'supplier_payable' => [self::LIABILITY, 'Supplier payable (pay-after)'],
        'kol_fees_payable' => [self::LIABILITY, 'KOL fees payable'],
        'pekanclip_fees_payable' => [self::LIABILITY, 'PekanClip fees payable'],
        'director_loan' => [self::LIABILITY, 'Director loan'],

        'share_capital' => [self::EQUITY, 'Share capital'],
        'retained_earnings' => [self::EQUITY, 'Retained earnings'],
        'distributions' => [self::EQUITY, 'Distributions'],

        'sales' => [self::INCOME, 'Sales (gross)'],
        'kol_promo_discounts' => [self::INCOME, 'KOL promo discounts'],
        'marketing_voucher_incentives' => [self::INCOME, 'Customer incentives – marketing vouchers'],
        'reseller_rebates' => [self::INCOME, 'Reseller rebates'],
        'membership_revenue' => [self::INCOME, 'Membership revenue'],
        'breakage' => [self::INCOME, 'Voucher and rebate breakage'],
        'affiliate_tier_fees' => [self::INCOME, 'Affiliate tier fees'],

        'supplier_cost' => [self::COST_OF_SALES, 'Supplier cost'],
        'supplier_balance_corrections' => [self::COST_OF_SALES, 'Supplier balance corrections'],

        'payment_processing' => [self::EXPENSE, 'Payment processing (net)'],
        'bank_charges' => [self::EXPENSE, 'Bank charges'],
        'affiliate_commission' => [self::EXPENSE, 'Affiliate commission'],
        'advertising_kol' => [self::EXPENSE, 'Advertising – KOL'],
        'advertising_pekanclip' => [self::EXPENSE, 'Advertising – PekanClip'],
        'advertising_other' => [self::EXPENSE, 'Advertising – other'],
        'software' => [self::EXPENSE, 'Software and tools'],
        'professional_fees' => [self::EXPENSE, 'Professional fees'],
        'salary' => [self::EXPENSE, 'Salary'],
        'other_expenses' => [self::EXPENSE, 'Other'],
        'reconciliation_difference' => [self::EXPENSE, 'Reconciliation difference'],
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
}
