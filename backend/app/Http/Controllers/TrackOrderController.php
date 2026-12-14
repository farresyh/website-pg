<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\Order\CustomerOrderPayload;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\PaymentQr;
use App\Services\Payment\PaymentReconciliationService;
use App\Support\StorefrontBrand;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Public "Track Order" lookup (ADR-011 — no Customer auth exists).
 * `order_number` is `PG-` + 12 random base36 chars (OrderNumberService —
 * ~62 bits from a CSPRNG), high enough entropy that knowing it is treated
 * as proof of ownership — the same trust model as a courier tracking
 * number or a Stripe payment link, no email/second factor required.
 *
 * Deliberately returns a narrow, customer-safe subset of Order —
 * never `cost_price`/`standard_selling_price`/`platform_profit`/
 * `affiliate_profit` (internal financial data) or
 * `supplier_response`/`payment_ref`/`supplier_ref` (internal
 * operational fields) — only what the paying customer needs to see
 * their own order's status.
 *
 * The shape is `CustomerOrderPayload` (ADR-065), shared with the
 * `OrderStatusUpdated` broadcast so the poll and the push stay identical.
 */
class TrackOrderController extends Controller
{
    private const CHECK_WINDOW_SECONDS = 10;

    public function show(string $orderNumber, StorefrontBrand $brand): JsonResponse
    {
        $order = Order::query()
            ->forStorefrontBrand($brand->get())
            ->with(['game:id,name,slug,validation_rules', 'package:id,name', 'review:id,order_id'])
            ->where('order_number', $orderNumber)
            ->first();

        // Same 404 body whether the number is unknown or belongs to
        // another brand's storefront — never confirm an order exists
        // under a storefront it wasn't placed on.
        if ($order === null) {
            return response()->json(['message' => 'No order found with that order number.'], 404);
        }

        return response()->json(CustomerOrderPayload::for($order));
    }

    /**
     * ADR-110 2026-10-29 addendum: the customer is back on the status page
     * (CHIP's `failure_redirect` lands here). Ask CHIP once about a Pending
     * order so a cancelled attempt fails now (voucher and quota given back)
     * instead of at the next sweep. Never worse than `show()`: a CHIP lookup
     * that fails or is skipped just returns the order as it is.
     */
    public function checkPayment(string $orderNumber, StorefrontBrand $brand, PaymentReconciliationService $reconciliation): JsonResponse
    {
        $order = Order::query()
            ->forStorefrontBrand($brand->get())
            ->with(['game:id,name,slug,validation_rules', 'package:id,name', 'review:id,order_id'])
            ->where('order_number', $orderNumber)
            ->first();

        if ($order === null) {
            return response()->json(['message' => 'No order found with that order number.'], 404);
        }

        // One CHIP call per order per window, however often the page asks.
        if ($order->payment_status === PaymentStatus::Pending
            && $order->payment_ref !== null
            && Cache::add("check-payment:{$order->id}", 1, self::CHECK_WINDOW_SECONDS)) {
            try {
                $reconciliation->reconcileOrder($order, earlyCheck: true);
                $order->refresh();
            } catch (Throwable $e) {
                Log::warning('Status-page payment check failed', ['order_number' => $order->order_number, 'error' => $e->getMessage()]);
            }
        }

        return response()->json(CustomerOrderPayload::for($order));
    }

    /**
     * ADR-022 2026-12-14 second addendum, decision 7: the QR as an image,
     * drawn here so the storefront needs no QR library and the broadcast
     * never carries an image. Brand-scoped like `show()`; 404 once the QR
     * has ended or the order is no longer Pending, and never cached.
     */
    public function qr(string $orderNumber, StorefrontBrand $brand): Response
    {
        $order = Order::query()->forStorefrontBrand($brand->get())->where('order_number', $orderNumber)->first();
        $payload = $order === null ? null : PaymentQr::livePayload($order);

        if ($payload === null) {
            return response('', 404);
        }

        $svg = (new Writer(new ImageRenderer(new RendererStyle(320, 2), new SvgImageBackEnd)))->writeString($payload);

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'no-store']);
    }
}
