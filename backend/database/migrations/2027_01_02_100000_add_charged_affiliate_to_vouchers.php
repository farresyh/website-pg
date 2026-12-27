<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-158 decision 16: who a voucher was charged to, frozen at issue. Null is
 * every voucher before it. Plain columns: a foreign key would make sqlite
 * rebuild a table the report views read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->unsignedBigInteger('charged_affiliate_id')->nullable()->after('affiliate_id')->index();
            $table->text('agreement_note')->nullable()->after('reason');
        });

        // The report assistant must be able to tell an affiliate's voucher from ours.
        $this->vouchersView('v.charged_affiliate_id, ');
    }

    public function down(): void
    {
        $this->vouchersView('');
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropIndex(['charged_affiliate_id']);
            $table->dropColumn(['charged_affiliate_id', 'agreement_note']);
        });
    }

    private function vouchersView(string $extra): void
    {
        DB::statement('DROP VIEW IF EXISTS llm_report_vouchers');
        DB::statement("CREATE VIEW llm_report_vouchers AS
            SELECT v.id AS voucher_id, v.source, v.status, v.currency, v.amount, v.remaining, v.expires_at, v.revoked_at,
                v.order_id, v.affiliate_id, {$extra}v.campaign_id, v.created_at
            FROM vouchers v");
    }
};
