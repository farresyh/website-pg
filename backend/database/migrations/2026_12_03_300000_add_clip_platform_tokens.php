<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ADR-148 PR 7 (M3, M8): a connected platform account's OAuth tokens. Encrypted on the model,
 * deleted at disconnect. `reauth_required_at` is set when the platform refuses a refresh: the
 * account's clips pause until the clipper reconnects. `clips.counted_views` becomes nullable: an
 * unpaid clip loses its view figure at disconnect (C7), which is not the same as zero views.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clipper_platform_accounts', function (Blueprint $table) {
            $table->text('access_token')->nullable()->after('external_id');
            $table->timestamp('access_expires_at')->nullable()->after('access_token');
            $table->text('refresh_token')->nullable()->after('access_expires_at');
            $table->timestamp('refresh_expires_at')->nullable()->after('refresh_token');
            $table->string('scopes', 255)->nullable()->after('refresh_expires_at');
            $table->timestamp('reauth_required_at')->nullable()->after('scopes');
        });

        Schema::table('clips', function (Blueprint $table) {
            $table->unsignedBigInteger('counted_views')->nullable()->default(0)->change();
        });
    }

    public function down(): void
    {
        DB::table('clips')->whereNull('counted_views')->update(['counted_views' => 0]);
        Schema::table('clips', function (Blueprint $table) {
            $table->unsignedBigInteger('counted_views')->default(0)->change();
        });

        Schema::table('clipper_platform_accounts', function (Blueprint $table) {
            $table->dropColumn(['access_token', 'access_expires_at', 'refresh_token', 'refresh_expires_at', 'scopes', 'reauth_required_at']);
        });
    }
};
