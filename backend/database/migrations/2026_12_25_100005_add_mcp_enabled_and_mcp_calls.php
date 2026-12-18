<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-155 decisions 13 and 14: the MCP switch (off until the founder turns
 * it on) and the 90-day log of every MCP call.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->boolean('mcp_enabled')->default(false);
        });

        Schema::create('mcp_calls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_user_id')->index();
            $table->string('client_id', 64)->nullable()->index();
            $table->string('tool', 64);
            $table->json('arguments')->nullable();
            $table->unsignedInteger('row_count')->nullable();
            $table->string('error', 255)->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_calls');
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('mcp_enabled');
        });
    }
};
