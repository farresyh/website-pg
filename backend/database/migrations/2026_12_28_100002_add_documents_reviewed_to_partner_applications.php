<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-133 2026-12-23 addendum, decision 9: the founder's "Documents reviewed" mark on a self-serve
 * application. Until it is set, `ResellerApiKeyService::issue()` refuses a key to its reseller.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_applications', function (Blueprint $table) {
            $table->timestamp('documents_reviewed_at')->nullable()->after('decided_by_admin_id');
            $table->foreignId('documents_reviewed_by_admin_id')->nullable()->after('documents_reviewed_at')
                ->constrained('admin_users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('partner_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('documents_reviewed_by_admin_id');
            $table->dropColumn('documents_reviewed_at');
        });
    }
};
