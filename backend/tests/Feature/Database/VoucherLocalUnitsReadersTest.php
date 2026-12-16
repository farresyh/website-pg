<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * ADR-154 2026-12-15 PR 5 addendum, "Guards and tests": a voucher's `amount` /
 * `remaining` (and a use's `amount` / `restored_amount`) are the MYR book every
 * accounting reader reads. A foreign voucher's own units are read only by its
 * one writer and the customer-facing surfaces listed here, so no report,
 * close or liability can sum SGD cents as sen.
 */
class VoucherLocalUnitsReadersTest extends TestCase
{
    private const ALLOWED = [
        'app/Models/Voucher.php',
        'app/Models/VoucherRedemption.php',
        'app/Services/Voucher/VoucherService.php',
        'app/Services/Notification/CustomerNotificationService.php',
    ];

    private const LOCAL_UNITS = '/charge_remaining_minor|charge_restored_minor|localRemaining\(|localAmount\(|faceValue\(|restoredCharge\(/';

    public function test_only_the_writer_and_customer_surfaces_read_a_vouchers_local_units(): void
    {
        $readers = [];
        foreach (File::allFiles(app_path()) as $file) {
            $path = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            if (! in_array($path, self::ALLOWED, true) && preg_match(self::LOCAL_UNITS, $file->getContents()) === 1) {
                $readers[] = $path;
            }
        }

        $this->assertSame([], $readers, 'A voucher\'s local units are read only by VoucherService and the customer surfaces; an accounting reader reads the MYR book.');
    }

    /**
     * PR 5b: a membership attempt's charge set and an order's member quota
     * debit are in local units; the ledger, the settlement gross and the FX
     * line read the attempt's `fee_sen` / `total_charged_sen`.
     */
    public function test_only_the_writers_and_the_amount_checks_read_a_membership_payments_local_units(): void
    {
        $allowed = [
            'app/Models/MembershipCheckoutAttempt.php',
            'app/Models/Order.php',
            'app/Models/Concerns/HasChargeSet.php',
            'app/Services/Region/RegionPrice.php',
            'app/Services/Order/OrderCharge.php',
            'app/Services/Checkout/CheckoutService.php',
            // Selects the columns `expectedCharge()` reads, to match a payout's charge.
            'app/Services/Accounting/SettlementReconciliationService.php',
            // Its own column: what the gateway says it charged, compared with `expectedCharge()`.
            'app/Models/SettledTransaction.php',
        ];
        $readers = [];
        foreach (File::allFiles(app_path()) as $file) {
            $path = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            $text = $file->getContents();
            $reads = preg_match('/member_quota_minor/', $text) === 1
                || (str_contains($text, 'MembershipCheckoutAttempt') && preg_match('/charge_(fee|amount)_minor/', $text) === 1);
            if ($reads && ! in_array($path, $allowed, true)) {
                $readers[] = $path;
            }
        }

        $this->assertSame([], $readers, 'A membership payment\'s local units are read only by its writers and amount checks; an accounting reader reads the MYR book.');
    }
}
