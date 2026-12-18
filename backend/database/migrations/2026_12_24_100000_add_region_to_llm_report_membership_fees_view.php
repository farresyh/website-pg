<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Item 229: the Report Assistant sees a membership fee's region, as the
 * Reports page splits it (`ReportService::membershipBreakdown()` reads
 * `memberships.region`). `amount` stays the MYR book. Otherwise the
 * 2026-09-12 view, unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP VIEW IF EXISTS llm_report_membership_fees');
        DB::statement($this->viewSql(withRegion: true));
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS llm_report_membership_fees');
        DB::statement($this->viewSql(withRegion: false));
    }

    private function viewSql(bool $withRegion): string
    {
        $createdAtKl = match (DB::connection()->getDriverName()) {
            'sqlite' => "datetime(ledger_entries.created_at, '+8 hours')",
            default => "CONVERT_TZ(ledger_entries.created_at, '+00:00', '+08:00')",
        };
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
                memberships.email AS member_email,{$region}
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
