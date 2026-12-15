<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-154 decision 28 (PR 6): the Report Assistant sees each order's region,
 * its currency, what the customer paid in that currency (`charged_minor`,
 * null for a Malaysian order), and once settled, the MYR the gateway paid
 * (`settled_sen`) and the FX difference (`fx_difference_sen`). Every other
 * money column stays the MYR book. The FX expression is a frozen copy of
 * `SettledTransaction::FX_DIFFERENCE_SQL` (a migration must not read app
 * code that may change); `LlmReportViewParityTest` holds the two equal.
 * This is the first `llm_report_*` view to read `chip_settled_transactions`.
 * Otherwise the 2026-11-06 view, unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP VIEW IF EXISTS llm_report_orders');
        DB::statement($this->viewSql(withRegion: true));
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS llm_report_orders');
        DB::statement($this->viewSql(withRegion: false));
    }

    private function viewSql(bool $withRegion): string
    {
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
        $fx = "CASE WHEN st.charge_currency <> 'MYR' AND st.local_gross_sen IS NOT NULL THEN st.amount_sen - st.local_gross_sen ELSE 0 END";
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
                orders.customer_email,
                orders.customer_phone,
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
};
