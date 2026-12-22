<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-133 2026-12-23 addendum, decisions 2–3: a self-serve applicant's password, hashed, used to sign
 * in before payment; moved to the portal login when the first top-up is paid, then cleared here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_applications', function (Blueprint $table) {
            $table->string('password')->nullable()->after('self_serve');
        });
    }

    public function down(): void
    {
        Schema::table('partner_applications', function (Blueprint $table) {
            $table->dropColumn('password');
        });
    }
};
