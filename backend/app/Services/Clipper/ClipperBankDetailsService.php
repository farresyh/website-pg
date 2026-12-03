<?php

namespace App\Services\Clipper;

use App\Jobs\SendClipperEmailJob;
use App\Models\AffiliateUser;
use App\Models\Clipper;
use App\Models\ClipperBankChange;
use App\Services\Backup\BackupFailureAlerter;
use App\Support\ContactMask;
use Illuminate\Support\Facades\DB;

/**
 * ADR-148 W3, W4: the one writer of a clipper's legal name and payout bank details (not
 * fillable on `Clipper`; the `AffiliateBankDetailsService` pattern). A monthly payout ticket
 * copies them when it opens, so a change is money: each one is kept in `clipper_bank_changes`,
 * and after the commit the clipper is emailed in their language and the admins are alerted.
 * A Malaysian bank needs no SWIFT (W2), so it is stored as null.
 */
final class ClipperBankDetailsService
{
    public function __construct(private readonly BackupFailureAlerter $alerter) {}

    /** @param  array{legal_name: string, bank_name: string, bank_account_no: string, bank_account_holder: string, bank_country: string, swift_bic?: ?string}  $details */
    public function change(Clipper $clipper, array $details, AffiliateUser $by): void
    {
        $details = [
            'legal_name' => trim($details['legal_name']),
            'bank_name' => trim($details['bank_name']),
            'bank_account_no' => preg_replace('/[\s-]+/', '', $details['bank_account_no']),
            'bank_account_holder' => trim($details['bank_account_holder']),
            'bank_country' => strtoupper($details['bank_country']),
            'swift_bic' => strtoupper($details['bank_country']) === 'MY' ? null : strtoupper(trim((string) ($details['swift_bic'] ?? ''))),
        ];

        // 'same' (nothing to do), 'set' (first time) or 'changed'.
        $outcome = DB::transaction(function () use ($clipper, $details, $by) {
            $locked = Clipper::query()->lockForUpdate()->findOrFail($clipper->id);
            $old = $locked->only(Clipper::BANK_FIELDS);
            if ($old === $details) {
                return 'same';
            }

            $locked->forceFill($details)->save();
            ClipperBankChange::query()->create([
                'clipper_id' => $locked->id,
                'affiliate_user_id' => $by->id,
                'old_details' => $old['bank_account_no'] === null ? null : $old,
                'new_details' => $details,
            ]);

            return $old['bank_account_no'] === null ? 'set' : 'changed';
        });

        if ($outcome === 'same') {
            return;
        }
        $clipper->forceFill($details);

        $account = sprintf('%s %s', $details['bank_name'], ContactMask::accountNo($details['bank_account_no']));
        if ($outcome === 'changed') {
            SendClipperEmailJob::dispatch($clipper->id, ClipperMailCopy::money($clipper->language, 'bank_changed', account: $account), '/payouts')->afterCommit();
        }
        DB::afterCommit(fn () => $this->alerter->alert(
            "PekanClip: {$clipper->display_name} {$outcome} their payout bank details",
            "To: {$account} ({$details['bank_country']}), holder {$details['bank_account_holder']}\n\nTheir next payout ticket uses these details. Check the change is genuine before approving it.",
            'Clipper bank',
        ));
    }
}
