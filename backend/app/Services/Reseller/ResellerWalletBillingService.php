<?php

namespace App\Services\Reseller;

use App\Models\PaymentMethod;
use App\Models\Reseller;
use App\Models\WalletTopupAttempt;
use App\Services\Ledger\LedgerOwnerType;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ADR-131 2026-11-26 addendum: a reseller's payments, newest first — every
 * CHIP top-up attempt in any state and every admin manual credit. Built from
 * ResellerWalletReceiptService's definitions, so a listed receipt number is
 * exactly one that downloads. One `UNION ALL` paged by the database, so the
 * order and the page count stay right however many rows there are.
 *
 * The row shape is narrow on purpose: never CHIP's own fee, its payment ref
 * or the checkout link (ADR-131 decision 6, ADR-135 decision 1). Written per
 * reseller, not per request, so an admin view can reuse it.
 */
final class ResellerWalletBillingService
{
    public const PER_PAGE = 20;

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function payments(Reseller $reseller, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $attempts = WalletTopupAttempt::query()
            ->where('wallet_topup_attempts.reseller_id', $reseller->id)
            ->leftJoin('ledger_entries as credit', function ($join) use ($reseller) {
                $join->on('credit.reference_id', '=', 'wallet_topup_attempts.id')
                    ->where('credit.reference_type', 'wallet_topup_attempt')
                    ->where('credit.type', 'wallet_topup')
                    ->where('credit.owner_type', LedgerOwnerType::ResellerWallet->value)
                    ->where('credit.owner_id', $reseller->id);
            })
            ->toBase()
            ->select([
                DB::raw("'attempt' as kind"),
                'wallet_topup_attempts.id as source_id',
                'wallet_topup_attempts.reference',
                'wallet_topup_attempts.amount_sen',
                'wallet_topup_attempts.total_charged_sen',
                'wallet_topup_attempts.channel_code',
                'wallet_topup_attempts.status',
                'wallet_topup_attempts.end_cause',
                'wallet_topup_attempts.expires_at',
                'credit.id as credit_id',
                DB::raw('COALESCE(credit.created_at, wallet_topup_attempts.created_at) as occurred_at'),
            ]);

        $manual = ResellerWalletReceiptService::manualCredits($reseller)
            ->toBase()
            ->select([
                DB::raw("'manual' as kind"),
                'id as source_id',
                DB::raw('NULL as reference'),
                'amount as amount_sen',
                'amount as total_charged_sen',
                DB::raw('NULL as channel_code'),
                DB::raw("'paid' as status"),
                DB::raw('NULL as end_cause'),
                DB::raw('NULL as expires_at'),
                'id as credit_id',
                'created_at as occurred_at',
            ]);

        $page = DB::query()
            ->fromSub($attempts->unionAll($manual), 'payments')
            ->orderByDesc('occurred_at')
            ->orderBy('kind')
            ->orderByDesc('source_id')
            ->paginate($perPage);

        $labels = PaymentMethod::labelsForChannels($page->getCollection()->pluck('channel_code')->filter()->all());

        return $page->through(fn (object $row) => $this->row($row, $labels));
    }

    /**
     * @param  array<string, string>  $labels
     * @return array<string, mixed>
     */
    private function row(object $row, array $labels): array
    {
        $manual = $row->kind === 'manual';
        // A receipt exists exactly when ResellerWalletReceiptService would render one.
        $paid = $row->status === WalletTopupAttemptStatus::Paid->value && $row->credit_id !== null;

        return [
            'kind' => $row->kind,
            'receipt_number' => match (true) {
                $manual => ResellerWalletReceiptService::manualNumber((int) $row->source_id),
                $paid => ResellerWalletReceiptService::attemptNumber($row->reference),
                default => null,
            },
            'date' => Carbon::parse($row->occurred_at)->toISOString(),
            'amount_sen' => (int) $row->amount_sen,
            'fee_sen' => $paid ? (int) $row->total_charged_sen - (int) $row->amount_sen : null,
            'total_sen' => $paid ? (int) $row->total_charged_sen : null,
            'method' => $manual
                ? ResellerWalletReceiptService::BANK_TRANSFER
                : ($labels[$row->channel_code] ?? ResellerWalletReceiptService::ONLINE_PAYMENT),
            'status' => $row->status,
            'end_cause' => $row->end_cause,
            'expires_at' => $row->status === WalletTopupAttemptStatus::Pending->value && $row->expires_at !== null
                ? Carbon::parse($row->expires_at)->toISOString()
                : null,
        ];
    }
}
