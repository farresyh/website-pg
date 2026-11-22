<?php

use App\Services\Supplier\SupplierCutoff;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-147 decision 1: the cutoff as minutes of the day in WIB, parsed once.
 * Null on either column means no cutoff. The raw `cutoff_start`/`cutoff_end`
 * strings stay for display. Backfilled from them; the next sync rewrites
 * both anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_products', function (Blueprint $table) {
            $table->unsignedSmallInteger('cutoff_start_min')->nullable()->after('cutoff_end');
            $table->unsignedSmallInteger('cutoff_end_min')->nullable()->after('cutoff_start_min');
        });

        DB::table('supplier_products')->whereNotNull('cutoff_start')->orderBy('id')
            ->select(['id', 'cutoff_start', 'cutoff_end'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $cutoff = SupplierCutoff::fromRaw($row->cutoff_start, $row->cutoff_end);

                    if ($cutoff !== null) {
                        DB::table('supplier_products')->where('id', $row->id)
                            ->update(['cutoff_start_min' => $cutoff->startMin, 'cutoff_end_min' => $cutoff->endMin]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('supplier_products', function (Blueprint $table) {
            $table->dropColumn(['cutoff_start_min', 'cutoff_end_min']);
        });
    }
};
