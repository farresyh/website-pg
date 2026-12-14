<?php

namespace App\Services\Accounting;

use App\Services\Payment\PaymentGatewayFactory;

/**
 * The words the month-end pack prints for each figure: the same labels the
 * admin's Monthly Summary and cash equation show, so the accountant and the
 * founder read one vocabulary (ADR-083 2026-11-25 addendum).
 */
final class MonthEndPackLabels
{
    public const PROFIT = [
        'gross_sales_sen' => 'Gross sales (before KOL promo)',
        'promo_discounts_sen' => 'Less: KOL promo code discounts',
        'sales_revenue_sen' => 'Revenue (recognised)',
        'membership_revenue_sen' => 'Membership revenue',
        'cogs_sen' => 'COGS (at funded cost)',
        'cogs_at_order_cost_sen' => '  COGS at per-order cost',
        'cogs_funding_difference_sen' => '  Order cost vs funded cost',
        'cogs_fallback_order_count' => '  Orders costed at the fallback rate (count)',
        'drawdowns_not_in_cogs_sen' => "Supplier drawdowns not in this month's COGS",
        'payment_processing_gain_loss_sen' => 'Payment processing net gain/(loss)',
        'foreign_exchange_gain_loss_sen' => 'Foreign exchange gain/(loss)',
        'supplier_prepaid_topup_sen' => 'Supplier prepaid — top-up',
        'pay_after_supplier_payments_sen' => 'Supplier payments — pay-after',
        'bank_transfer_fees_sen' => 'Bank / transfer fees',
        'affiliate_commission_expense_sen' => 'Affiliate commission expense',
        'affiliate_tier_fees_sen' => 'Affiliate tier fees (from earnings, no cash)',
        'voucher_breakage_sen' => 'Voucher breakage',
        'supplier_manual_adjustments_sen' => 'Supplier balance corrections',
        'reseller_rebates_sen' => 'Less: reseller rebates',
        'reseller_rebate_breakage_sen' => 'Reseller rebate breakage',
        'failed_order_credit_issued_sen' => 'Failed-order store credit issued',
        'failed_order_credit_refunded_sen' => 'Failed-order store credit refunded in cash',
        'reseller_wallet_balance_sen' => 'Reseller wallet balance',
        'envelope_manual_expenses_sen' => 'Manual expenses (Envelope)',
        'marketing_vouchers_envelope_sen' => 'Marketing vouchers (Envelope), net',
        'kol_fees_accrued_sen' => 'KOL fees — expense (accrued)',
        'kol_fees_paid_sen' => 'KOL fees — paid (cash)',
        'kol_prepaid_balance_sen' => 'KOL fees — prepaid / (owed) at month end',
        'clip_fees_accrued_sen' => 'PekanClip clip fees — expense (accrued)',
        'clip_fees_paid_sen' => 'PekanClip clip fees — paid (cash)',
        'clip_fees_payable_sen' => 'PekanClip clip fees — owed / (receivable) at month end',
        'operating_profit_sen' => 'Operating profit',
    ];

    public const POSITION = [
        'supplier_prepaid_sen' => 'Supplier prepaid balance (historical cost)',
        'chip_unsettled_net_sen' => 'CHIP paid, not settled yet (less the fee each customer paid)',
        'envelopes_sen' => 'Envelopes (after this allocation)',
        'reseller_wallets_sen' => 'Reseller wallet balances',
        'affiliate_earnings_sen' => 'Affiliate earnings not withdrawn',
        'affiliate_withdrawals_unpaid_sen' => 'Affiliate withdrawals approved, not paid',
        'vouchers_outstanding_sen' => 'Vouchers customers can still spend',
        'orders_undelivered_sen' => 'Orders paid, not delivered or compensated',
        'supplier_payable_sen' => 'Owed to pay-after suppliers',
        'reseller_rebates_payable_sen' => 'Reseller rebates earned, not claimed yet',
    ];

    public static function profit(string $key): string
    {
        // ADR-022 2026-12-04 addendum, decision 24: a gateway's share of the payment processing line.
        if (! isset(self::PROFIT[$key]) && preg_match('/^payment_processing_gain_loss_(\w+)_sen$/', $key, $m)) {
            return '  of which '.self::gatewayName($m[1]);
        }

        return self::PROFIT[$key] ?? $key;
    }

    /** How a gateway is written for people: its own declaration (ADR-022 multi-gateway review addendum, decision 7). */
    public static function gatewayName(string $gateway): string
    {
        return app(PaymentGatewayFactory::class)->displayName($gateway);
    }

    public static function position(string $key): string
    {
        // ADR-022 2026-12-04 addendum, decision 24: a gateway's own "paid, not settled" asset.
        if (! isset(self::POSITION[$key]) && preg_match('/^(\w+)_unsettled_net_sen$/', $key, $m)) {
            return self::gatewayName($m[1]).' paid, not settled yet (less the fee each customer paid)';
        }

        return self::POSITION[$key] ?? $key;
    }

    /**
     * A stored figure set in the order these labels list it. MySQL keeps a
     * JSON column's keys in its own order, not the order they were written,
     * so a close read back from it would print jumbled. Keys with no label
     * (none today) follow in their stored order.
     *
     * @param  array<string, mixed>  $figures
     * @param  array<string, string>  $labels  self::PROFIT or self::POSITION
     * @return array<string, mixed>
     */
    public static function ordered(array $figures, array $labels): array
    {
        return [...array_intersect_key(array_merge($labels, $figures), $figures), ...array_diff_key($figures, $labels)];
    }
}
