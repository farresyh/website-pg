<?php

use App\Models\Supplier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-146 2026-12-10 addendum: each Chrome that relays the optimizer's
 * panel calls (Q7), the run each one serves (Q3), and the stored panel
 * cookie removed (Q9): the session now lives in the founder's Chrome only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digiflazz_relay_devices', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->char('token_hash', 64)->unique();
            $table->string('state', 20)->nullable();
            $table->string('extension_version', 20)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::table('digiflazz_seller_runs', function (Blueprint $table) {
            $table->foreignId('relay_device_id')->nullable()->after('trigger')->constrained('digiflazz_relay_devices')->nullOnDelete();
        });

        Supplier::query()->where('driver', 'digiflazz')->get()->each(function (Supplier $supplier) {
            $config = $supplier->api_config ?? [];

            if (array_key_exists('panel_session_cookie', $config)) {
                unset($config['panel_session_cookie']);
                $supplier->update(['api_config' => $config]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('digiflazz_seller_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('relay_device_id');
        });

        Schema::dropIfExists('digiflazz_relay_devices');
    }
};
