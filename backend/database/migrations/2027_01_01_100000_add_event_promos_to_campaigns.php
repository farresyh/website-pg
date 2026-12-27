<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** ADR-158 decisions 1, 3, 9 and 15: an event promo is a campaign of its own kind, with a frozen payer. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->string('kind', 10)->default('kol')->after('affiliate_id');
            $table->string('funded_by', 10)->default('platform')->after('kind');
            $table->text('agreement_note')->nullable()->after('name');
        });

        Schema::table('promo_codes', function (Blueprint $table) {
            $table->unsignedInteger('min_order_sen')->nullable()->after('max_discount_sen');
        });

        // The report assistant's campaigns are KOL campaigns, as every other reader's.
        $this->campaignsView("WHERE campaigns.kind = 'kol'");
    }

    public function down(): void
    {
        $this->campaignsView('');
        Schema::table('promo_codes', fn (Blueprint $table) => $table->dropColumn('min_order_sen'));
        Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn(['kind', 'funded_by', 'agreement_note']));
    }

    private function campaignsView(string $where): void
    {
        DB::statement('DROP VIEW IF EXISTS llm_report_campaigns');
        DB::statement("CREATE VIEW llm_report_campaigns AS
            SELECT campaigns.id AS campaign_id, campaigns.name, campaigns.affiliate_id,
                affiliates.business_name AS affiliate_name, campaigns.ended_at, campaigns.created_at
            FROM campaigns
            LEFT JOIN affiliates ON affiliates.id = campaigns.affiliate_id
            {$where}");
    }
};
