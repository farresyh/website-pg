<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-155 decision 12: the report views widen to what the admin panel shows
 * as tables. One migration, so prod grants `report_assistant` once (S13).
 * Never a voucher code (it is spendable credit), customer contact (masked
 * as ContactMask::email()), notes or bank details (decision 10).
 * Timestamps are UTC. A voucher's own currency units stay out: only
 * VoucherService and the customer surfaces read them (ADR-154).
 */
return new class extends Migration
{
    private const VIEWS = [
        'llm_report_supplier_products', 'llm_report_price_changes', 'llm_report_seller_decisions',
        'llm_report_vouchers', 'llm_report_memberships', 'llm_report_campaigns', 'llm_report_partner_balances',
    ];

    public function up(): void
    {
        $this->down();

        DB::statement('CREATE VIEW llm_report_supplier_products AS
            SELECT sp.id AS supplier_product_id, suppliers.name AS supplier_name, sp.external_ref AS sku, sp.name,
                sp.category_raw, sp.group_label, sp.type, sp.price_sen, sp.raw_price, sp.raw_currency,
                sp.status_raw, sp.status_since, sp.last_synced_at
            FROM supplier_products sp
            LEFT JOIN suppliers ON suppliers.id = sp.supplier_id');

        DB::statement('CREATE VIEW llm_report_price_changes AS
            SELECT pc.id AS price_change_id, pc.price_sync_run_id, pc.package_id, packages.name AS package_name,
                games.name AS game_name, pc.old_cost_price, pc.proposed_cost_price,
                pc.old_standard_selling_price, pc.proposed_standard_selling_price, pc.status, pc.created_at, pc.updated_at
            FROM pending_price_changes pc
            LEFT JOIN packages ON packages.id = pc.package_id
            LEFT JOIN games ON games.id = packages.game_id');

        DB::statement('CREATE VIEW llm_report_seller_decisions AS
            SELECT d.id AS decision_id, d.run_id, runs.mode AS run_mode, runs.started_at AS run_started_at,
                d.package_id, d.game_id, games.name AS game_name, d.sku, d.action, d.reason, d.outcome,
                d.from_seller, d.from_price_idr, d.to_seller, d.to_price_idr, d.pricelist_price_idr,
                d.units_30d, d.estimated_monthly_saving_sen
            FROM digiflazz_seller_decisions d
            LEFT JOIN digiflazz_seller_runs runs ON runs.id = d.run_id
            LEFT JOIN games ON games.id = d.game_id');

        DB::statement('CREATE VIEW llm_report_vouchers AS
            SELECT v.id AS voucher_id, v.source, v.status, v.currency, v.amount, v.remaining, v.expires_at, v.revoked_at,
                v.order_id, v.affiliate_id, v.campaign_id, v.created_at
            FROM vouchers v');

        DB::statement('CREATE VIEW llm_report_memberships AS
            SELECT m.id AS membership_id, '.$this->maskEmail('m.email').' AS member_email_masked,
                membership_plans.name AS plan_name, m.status, m.region, m.affiliate_id,
                m.cycle_started_at, m.quota_remaining_minor, m.expires_at, m.created_at
            FROM memberships m
            LEFT JOIN membership_plans ON membership_plans.id = m.membership_plan_id');

        DB::statement('CREATE VIEW llm_report_campaigns AS
            SELECT campaigns.id AS campaign_id, campaigns.name, campaigns.affiliate_id,
                affiliates.business_name AS affiliate_name, campaigns.ended_at, campaigns.created_at
            FROM campaigns
            LEFT JOIN affiliates ON affiliates.id = campaigns.affiliate_id');

        // LedgerService::balance(): the plain sum of an owner's entries.
        DB::statement("CREATE VIEW llm_report_partner_balances AS
            SELECT 'affiliate' AS owner_type, affiliates.id AS owner_id, affiliates.business_name AS name,
                affiliates.status AS status, affiliates.is_owned AS is_owned_brand,
                COALESCE((SELECT SUM(le.amount) FROM ledger_entries le WHERE le.owner_type = 'affiliate' AND le.owner_id = affiliates.id), 0) AS balance
            FROM affiliates WHERE affiliates.deleted_at IS NULL
            UNION ALL
            SELECT 'reseller_wallet', resellers.id, resellers.business_name,
                CASE WHEN resellers.is_active THEN 'active' ELSE 'inactive' END, 0,
                COALESCE((SELECT SUM(le.amount) FROM ledger_entries le WHERE le.owner_type = 'reseller_wallet' AND le.owner_id = resellers.id), 0)
            FROM resellers WHERE resellers.deleted_at IS NULL");
    }

    public function down(): void
    {
        foreach (self::VIEWS as $view) {
            DB::statement("DROP VIEW IF EXISTS {$view}");
        }
    }

    /** ContactMask::email(), frozen here as in 2026_12_25_100006. */
    private function maskEmail(string $column): string
    {
        $parts = ["SUBSTR({$column}, 1, 1)", "'••••'", "SUBSTR({$column}, INSTR({$column}, '@'))"];
        $masked = DB::connection()->getDriverName() === 'sqlite' ? implode(' || ', $parts) : 'CONCAT('.implode(', ', $parts).')';

        return "CASE WHEN {$column} IS NULL OR {$column} = '' THEN NULL WHEN INSTR({$column}, '@') = 0 THEN {$column} ELSE {$masked} END";
    }
};
