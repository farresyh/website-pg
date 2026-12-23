<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADR-148 Y4: when an account's access was last proven (a refresh or a call with its token). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clipper_platform_accounts', function (Blueprint $table) {
            $table->timestamp('access_checked_at')->nullable()->after('reauth_required_at');
        });
    }

    public function down(): void
    {
        Schema::table('clipper_platform_accounts', function (Blueprint $table) {
            $table->dropColumn('access_checked_at');
        });
    }
};
