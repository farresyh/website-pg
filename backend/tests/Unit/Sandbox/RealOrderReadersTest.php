<?php

namespace Tests\Unit\Sandbox;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * ADR-160 decision 5: code that searches orders says whether it means the
 * real ones: `real()`, `paidAndReal()`, `ofRealOrder()` or `is_test`. A search
 * that says neither is listed here with why a test order cannot reach it, so
 * a new one fails until somebody has thought about it.
 */
class RealOrderReadersTest extends TestCase
{
    private const ALLOWED = [
        // One order, by a number or key the caller already has.
        'Http/Controllers/CheckoutController.php' => 2,
        'Http/Controllers/TrackOrderController.php' => 3,
        'Http/Controllers/Webhooks/DigiflazzWebhookController.php' => 2,
        'Http/Controllers/Webhooks/GamevionWebhookController.php' => 2,
        'Mcp/Tools/GetOrder.php' => 1,
        'Services/CsAssistant/CsChatContext.php' => 2,
        'Services/Notification/CustomerWhatsAppInboundService.php' => 1,
        'Services/Order/OrderNumberService.php' => 1,
        // By gateway, payment reference or membership: a test order has none.
        'Console/Commands/Accounting/CheckLateSettlementsCommand.php' => 1,
        'Console/Commands/Payment/ReconcilePendingPaymentsCommand.php' => 1,
        'Http/Controllers/Admin/MembershipController.php' => 1,
        'Http/Controllers/MembershipController.php' => 1,
        'Services/Accounting/SettlementReconciliationService.php' => 1,
        'Services/Payment/PaymentEventRouter.php' => 1,
        'Services/Payment/PaymentMethodHealth.php' => 1,
        // A late supplier failure, reported by a real supplier.
        'Services/Fulfillment/LateFailureReopenService.php' => 1,
        // Scoped by the class's own inRange(), which reads is_test.
        'Services/Accounting/RecognisedRevenue.php' => 6,
        // "Has any order": a test order's row must keep what it points to.
        'Http/Controllers/GameController.php' => 1,
        'Http/Controllers/PackageController.php' => 1,
        'Http/Controllers/Middleware/SupplierController.php' => 1,
    ];

    private const SEARCH = "/(?<![A-Za-z])Order::query\(\)|OrderDeliveryLeg::query\(\)|DB::table\('orders'\)/";

    /** Says which orders it means, or names one order by id. */
    private const ANSWERED = "/is_test|ofResellerApi|partnerTest|real\(\)|paidAndReal|ofRealOrder|find\(|findOrFail\(|whereKey\(|whereIn\('id'|whereIntegerInRaw\('id'|where\('id'|where\('order_id'|create\(/";

    public function test_every_search_for_orders_says_whether_test_orders_count(): void
    {
        $app = dirname(__DIR__, 3).'/app/';
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', file_get_contents($file->getPathname()));
            preg_match_all(self::SEARCH, $code, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [, $at]) {
                $statement = substr($code, $at, (strpos($code, ';', $at) ?: strlen($code)) - $at);

                if (! preg_match(self::ANSWERED, $statement)) {
                    $path = substr($file->getPathname(), strlen($app));
                    $found[$path] = ($found[$path] ?? 0) + 1;
                }
            }
        }

        ksort($found);
        $allowed = self::ALLOWED;
        ksort($allowed);

        $this->assertSame($allowed, $found);
    }
}
