<?php

namespace App\Services\Accounting;

use App\Jobs\BuildMonthEndPackJob;
use App\Models\AccountingPeriodClose;
use App\Models\MonthEndPack;
use App\Services\Backup\BackupFailureAlerter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * ADR-083 2026-11-25 addendum, decision 1: the life of a month-end pack.
 * A close asks for version 1; late proof on a closed month asks for the next
 * version (the earlier one is kept); a failed build is retried as the next
 * version from Month Close; a reopen voids them all. Files are never
 * deleted (LHDN: keep seven years).
 */
final class MonthEndPackService
{
    public function __construct(
        private readonly MonthEndPackBuilder $builder,
        private readonly BackupFailureAlerter $alerter,
    ) {}

    /** Queues the next version of the close's pack once the current transaction commits. */
    public function request(AccountingPeriodClose $close, string $reason): MonthEndPack
    {
        return DB::transaction(function () use ($close, $reason) {
            $locked = AccountingPeriodClose::query()->lockForUpdate()->findOrFail($close->id);
            $pack = MonthEndPack::query()->create([
                'accounting_period_close_id' => $locked->id,
                'version' => (int) MonthEndPack::query()->where('accounting_period_close_id', $locked->id)->max('version') + 1,
                'status' => MonthEndPack::PENDING,
                'reason' => Str::limit($reason, 200, ''),
            ]);
            BuildMonthEndPackJob::dispatch($pack->id)->afterCommit();

            return $pack;
        });
    }

    /** Late proof for a record in a closed month: that month's pack is built again. */
    public function requestForDate(string $klDate, string $reason): ?MonthEndPack
    {
        $close = AccountingPeriodClose::query()->active()->whereDate('period_month', substr($klDate, 0, 7).'-01')->first();

        return $close === null ? null : $this->request($close, $reason);
    }

    public function build(MonthEndPack $pack): void
    {
        $pack->refresh();
        if ($pack->status !== MonthEndPack::PENDING || $pack->voided_at !== null) {
            return;
        }

        $close = $pack->close;
        $label = $close->period_month->format('F Y');
        $zip = null;

        try {
            $zip = $this->builder->build($close, $pack->version);
            $path = sprintf('accounting/month-end-packs/%s/month-end-pack-%s-v%d.zip', $close->period_month->format('Y/m'), $close->period_month->format('Y-m'), $pack->version);
            Storage::disk(config('filesystems.accounting_disk'))->put($path, fopen($zip, 'r'));
            $pack->update(['status' => MonthEndPack::READY, 'path' => $path, 'size_bytes' => filesize($zip), 'built_at' => now(), 'error' => null]);
            Log::info('Month-end pack built', ['close_id' => $close->id, 'version' => $pack->version, 'bytes' => $pack->size_bytes]);
        } catch (Throwable $e) {
            report($e);
            $pack->update(['status' => MonthEndPack::FAILED, 'error' => Str::limit($e->getMessage(), 1000)]);
            $this->alerter->alert("{$label}, version {$pack->version}", "The month-end pack could not be built: {$e->getMessage()} Retry it from Month Close once the cause is fixed.", 'Month-end pack');
        } finally {
            if ($zip !== null && is_file($zip)) {
                unlink($zip);
            }
        }
    }

    /** A reopened close: its packs stay on file but are no longer the month's record. */
    public function voidFor(AccountingPeriodClose $close): void
    {
        MonthEndPack::query()->where('accounting_period_close_id', $close->id)->whereNull('voided_at')->update(['voided_at' => now()]);
    }

    /** @return ?array{id: int, version: int, status: string, reason: string, error: ?string, built_at: ?string, size_bytes: ?int} */
    public function latestFor(AccountingPeriodClose $close): ?array
    {
        $pack = MonthEndPack::query()->where('accounting_period_close_id', $close->id)->whereNull('voided_at')->latest('version')->first();

        return $pack === null ? null : [
            'id' => $pack->id, 'version' => $pack->version, 'status' => $pack->status, 'reason' => $pack->reason,
            'error' => $pack->error, 'built_at' => $pack->built_at?->toIso8601String(), 'size_bytes' => $pack->size_bytes,
        ];
    }
}
