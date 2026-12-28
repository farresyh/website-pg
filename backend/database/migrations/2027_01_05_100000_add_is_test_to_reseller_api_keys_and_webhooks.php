<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-161 decisions 1 and 6: a key or an endpoint is live or for tests,
     * and an account may have one endpoint of each.
     */
    public function up(): void
    {
        Schema::table('reseller_api_keys', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->after('reseller_id');
        });

        Schema::table('reseller_webhooks', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->after('reseller_id');
            // Before the old one goes: MySQL keeps an index on a foreign key at all times.
            $table->unique(['reseller_id', 'is_test']);
        });

        Schema::table('reseller_webhooks', function (Blueprint $table) {
            $table->dropUnique(['reseller_id']);
        });
    }

    public function down(): void
    {
        // Without the column a test key would become a live one.
        DB::table('reseller_api_keys')->where('is_test', true)->delete();
        DB::table('reseller_webhooks')->where('is_test', true)->delete();

        Schema::table('reseller_webhooks', function (Blueprint $table) {
            $table->unique('reseller_id');
        });
        Schema::table('reseller_webhooks', function (Blueprint $table) {
            $table->dropUnique(['reseller_id', 'is_test']);
            $table->dropColumn('is_test');
        });
        Schema::table('reseller_api_keys', function (Blueprint $table) {
            $table->dropColumn('is_test');
        });
    }
};
