<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-155 decision 9 (S1, Q19): the Report Assistant views never carry raw
 * customer contact. `llm_report_orders` swaps `customer_email` /
 * `customer_phone` for `customer_email_masked` / `customer_phone_masked`
 * plus `customer_key` (the buyer's first order id by email: stable, counts
 * unique and repeat customers, reveals nothing). `llm_report_membership_fees`
 * swaps `member_email` for `member_email_masked` (`membership_id` already
 * keys the member). The email mask is ContactMask::email()'s; the phone keeps
 * its last 3 digits. Both views are otherwise frozen copies of their latest
 * versions (2026-12-18 orders, 2026-12-24 membership fees);
 * `LlmReportViewParityTest` holds the masks to ContactMask. One fix rides
 * along: the FX difference casts its BIGINT UNSIGNED columns, which MySQL
 * would refuse to subtract into a negative (an FX loss), as
 * SettledTransaction::FX_DIFFERENCE_SQL now does too.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->recreate(masked: true);
    }

    public function down(): void
    {
        $this->recreate(masked: false);
    }

    private function recreate(bool $masked): void
    {
        DB::statement('DROP VIEW IF EXISTS llm_report_orders');
        DB::statement($this->ordersSql($masked));
        DB::statement('DROP VIEW IF EXISTS llm_report_membership_fees');
        DB::statement($this->membershipSql($masked));
    }

    private function maskedContact(): string
    {
        $phone = $this->concat(["'••••'", 'SUBSTR(orders.customer_phone_msisdn, -3)']);

        return '                '.$this->maskEmail('orders.customer_email')." AS customer_email_masked,
                CASE WHEN orders.customer_phone_msisdn IS NULL OR orders.customer_phone_msisdn = '' THEN NULL ELSE {$phone} END AS customer_phone_masked,
                (SELECT MIN(first_order.id) FROM orders first_order WHERE first_order.customer_email = orders.customer_email) AS customer_key,";
    }

    /** ContactMask::email(): `john@gmail.com` -> `j••••@gmail.com`. */
    private function maskEmail(string $column): string
    {
        $masked = $this->concat(["SUBSTR({$column}, 1, 1)", "'••••'", "SUBSTR({$column}, INSTR({$column}, '@'))"]);

        return "CASE WHEN {$column} IS NULL OR {$column} = '' THEN NULL WHEN INSTR({$column}, '@') = 0 THEN {$column} ELSE {$masked} END";
    }

    /** @param  list<string>  $parts */
    private function concat(array $parts): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? implode(' || ', $parts)
            : 'CONCAT('.implode(', ', $parts).')';
    }

    private function ordersSql(bool $masked): string
    {
        $withRegion = true;
        $contact = $masked ? $this->maskedContact() : "                orders.customer_email,\n                orders.customer_phone,";
        $paidAtKl = match (DB::connection()->getDriverName()) {
            'sqlite' => "datetime(orders.paid_at, '+8 hours')",
            default => "CONVERT_TZ(orders.paid_at, '+00:00', '+08:00')",
        };
        $walletRefund = "COALESCE((
                    SELECT SUM(wr.amount) FROM ledger_entries wr
                    WHERE wr.reference_type = 'order' AND wr.reference_id = orders.id AND wr.type = 'wallet_refund'
                ), 0)";
        $recognisedAtKl = match (DB::connection()->getDriverName()) {
            'sqlite' => "datetime(orders.recognised_at, '+8 hours')",
            default => "CONVERT_TZ(orders.recognised_at, '+00:00', '+08:00')",
        };
        $recognitionColumns = "{$recognisedAtKl} AS recognised_at_kl,
                orders.placed_via,";
        $affiliateColumns = 'CASE WHEN orders.wallet_reseller_id IS NULL THEN orders.affiliate_id END AS affiliate_id,
                CASE WHEN orders.wallet_reseller_id IS NULL THEN affiliates.business_name END AS affiliate_name,';
        $settled = fn (string $expr) => "(SELECT SUM({$expr}) FROM chip_settled_transactions st WHERE st.matched_type = 'order' AND st.matched_id = orders.id)";
        $fx = "CASE WHEN st.charge_currency <> 'MYR' AND st.local_gross_sen IS NOT NULL THEN CAST(st.amount_sen AS SIGNED) - CAST(st.local_gross_sen AS SIGNED) ELSE 0 END";
        $region = $withRegion ? "orders.region,
                orders.currency,
                orders.charge_amount_minor AS charged_minor,
                {$settled('st.amount_sen')} AS settled_sen,
                {$settled($fx)} AS fx_difference_sen," : '';

        return "
            CREATE VIEW llm_report_orders AS
            SELECT
                orders.id AS order_id,
                orders.order_number,
                {$paidAtKl} AS paid_at_kl,
                {$recognitionColumns}
{$contact}
                orders.game_id,
                games.name AS game_name,
                orders.package_id,
                packages.name AS package_name,
                orders.payment_method,
                orders.pricing_basis,
                orders.delivery_status,
                {$affiliateColumns}
                orders.wallet_reseller_id,
                resellers.business_name AS reseller_name,
                orders.supplier_id,
                suppliers.name AS supplier_name,
                orders.cost_price,
                orders.cost_rate,
                orders.transaction_fee,
                orders.voucher_discount,
                orders.promo_discount_sen,
                {$region}
                orders.affiliate_markup_pct,
                orders.wholesale_markup_pct,
                orders.final_amount,
                {$walletRefund} AS wallet_refund,
                orders.final_amount - {$walletRefund} AS net_sales,
                orders.normal_selling_price,
                orders.selling_price,
                COALESCE((
                    SELECT SUM(le.amount) FROM ledger_entries le
                    WHERE le.reference_type = 'order' AND le.reference_id = orders.id
                        AND le.type = 'order_profit' AND le.owner_type = 'platform'
                ), 0) AS platform_profit,
                COALESCE((
                    SELECT SUM(le.amount) FROM ledger_entries le
                    WHERE le.reference_type = 'order' AND le.reference_id = orders.id
                        AND le.type = 'order_profit' AND le.owner_type = 'affiliate'
                ), 0) AS affiliate_profit
            FROM orders
            LEFT JOIN games ON games.id = orders.game_id
            LEFT JOIN packages ON packages.id = orders.package_id
            LEFT JOIN affiliates ON affiliates.id = orders.affiliate_id
            LEFT JOIN resellers ON resellers.id = orders.wallet_reseller_id
            LEFT JOIN suppliers ON suppliers.id = orders.supplier_id
            WHERE orders.is_test = 0
                AND orders.payment_status = 'paid'
                AND orders.paid_at IS NOT NULL
        ";
    }

    private function membershipSql(bool $masked): string
    {
        $withRegion = true;
        $createdAtKl = match (DB::connection()->getDriverName()) {
            'sqlite' => "datetime(ledger_entries.created_at, '+8 hours')",
            default => "CONVERT_TZ(ledger_entries.created_at, '+00:00', '+08:00')",
        };
        $memberEmail = $masked ? $this->maskEmail('memberships.email').' AS member_email_masked,' : 'memberships.email AS member_email,';
        $region = $withRegion ? "\n                memberships.region," : '';

        return "
            CREATE VIEW llm_report_membership_fees AS
            SELECT
                ledger_entries.id AS fee_id,
                {$createdAtKl} AS created_at_kl,
                ledger_entries.amount,
                memberships.id AS membership_id,
                memberships.affiliate_id,
                affiliates.business_name AS affiliate_name,
                {$memberEmail}{$region}
                membership_plans.id AS plan_id,
                membership_plans.name AS plan_name
            FROM ledger_entries
            INNER JOIN memberships ON memberships.id = ledger_entries.reference_id
                AND ledger_entries.reference_type = 'membership'
            LEFT JOIN membership_plans ON membership_plans.id = memberships.membership_plan_id
            LEFT JOIN affiliates ON affiliates.id = memberships.affiliate_id
            WHERE ledger_entries.type = 'membership_fee'
        ";
    }
};
