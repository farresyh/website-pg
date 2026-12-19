<?php

namespace App\Http\Controllers\Middleware;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaymentMethodCatalogController;
use App\Http\Requests\Middleware\UpdatePaymentMethodFeeRequest;
use App\Http\Requests\Middleware\UpdatePaymentMethodStatusRequest;
use App\Http\Requests\Middleware\UpdatePaymentMethodSurfacesRequest;
use App\Http\Requests\Middleware\UpdatePaymentMethodWindowRequest;
use App\Models\PaymentMethod;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentCustomer;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Payment\PaymentRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SET-7/SET-11 — see the create_payment_methods_table migration's doc
 * comment for the full "why /middleware, why admin-curated not synced"
 * reasoning. Lives under Middleware (not Admin\Settings) per founder
 * decision, 2026-07-25 — grouped with other external-integration-health
 * tooling rather than general platform settings.
 */
class PaymentMethodController extends Controller
{
    /**
     * ADR-014: same 60s-TTL, invalidate-on-write policy as
     * GameController — see that class's own doc comment.
     */
    private const CACHE_TTL_SECONDS = 60;

    private const CACHE_KEY = 'catalog.payment_methods.index';

    /**
     * Only the unfiltered listing (no category) is cached — see
     * GameController::index()'s identical reasoning.
     */
    public function index(Request $request): JsonResponse
    {
        $category = $request->query('category');

        if ($category === null) {
            return response()->json(Cache::remember(
                self::CACHE_KEY,
                self::CACHE_TTL_SECONDS,
                // ->toArray(), not the raw Collection — this app's
                // `database` cache store corrupts a cached value that
                // still has real objects nested inside it on the next
                // read (found live, 2026-07-26 — see GameController's/
                // CatalogController's doc comments for the full story;
                // this exact same bug was found here too during a docs
                // accuracy pass, not caught in the original sweep).
                fn () => PaymentMethod::query()->orderBy('category')->orderBy('label')->get()->toArray(),
            ));
        }

        return response()->json(
            PaymentMethod::query()->where('category', $category)->orderBy('category')->orderBy('label')->get(),
        );
    }

    /**
     * Inline on/off toggle, same pattern as PackageController's own
     * updateStatus — admin flips this only after confirming the
     * channel actually works (own Dashboard or the test() action
     * below), never on by default (the migration seeds is_active=false).
     */
    public function updateStatus(UpdatePaymentMethodStatusRequest $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $isActive = $request->validated('is_active');

        // ADR-022 2026-12-11 Curlec addendum, decision 3: switching a method on
        // turns its other gateways' rows off in the same transaction, so checkout
        // never shows the method twice and is never without it in between. A
        // started payment keeps its own gateway (2026-11-14 addendum). Keyed on
        // the method and its currency (ADR-154 2026-12-14 addendum, decision 4).
        DB::transaction(function () use ($paymentMethod, $isActive) {
            if ($isActive && $paymentMethod->method_key !== null) {
                PaymentMethod::query()->where('method_key', $paymentMethod->method_key)->where('currency', $paymentMethod->currency)->where('id', '!=', $paymentMethod->id)
                    ->where('is_active', true)->update(['is_active' => false]);
            }
            $paymentMethod->update(['is_active' => $isActive]);
        });
        Cache::forget(self::CACHE_KEY);
        // This, updateSurfaces() and updateFee() (the minimum order) change
        // what the public listing shows; test() doesn't.
        PaymentMethodCatalogController::forgetCache();

        return response()->json($paymentMethod);
    }

    /**
     * ADR-022 2026-12-04 addendum, decision 14: where this method is
     * offered (storefront, Membership, reseller top-up). Changes what the
     * public listing shows, so its cache goes too.
     */
    public function updateSurfaces(UpdatePaymentMethodSurfacesRequest $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $paymentMethod->update($request->validated());
        Cache::forget(self::CACHE_KEY);
        PaymentMethodCatalogController::forgetCache();

        return response()->json($paymentMethod);
    }

    /** The fee and the minimum order (ADR-022 2026-12-11 PayLater addendum, decision 12): the minimum is on the public listing, so its cache goes too. */
    public function updateFee(UpdatePaymentMethodFeeRequest $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $paymentMethod->update($request->validated());
        Cache::forget(self::CACHE_KEY);
        PaymentMethodCatalogController::forgetCache();

        return response()->json($paymentMethod);
    }

    /**
     * The payment window and the QR's life (ADR-022 2026-12-14 second
     * addendum, decision 1). A QR method is offered on the storefront only
     * (decision 9, read in `PaymentMethod::scopeShowableOn()`).
     */
    public function updateWindow(UpdatePaymentMethodWindowRequest $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $paymentMethod->update($request->validated());
        Cache::forget(self::CACHE_KEY);
        PaymentMethodCatalogController::forgetCache();

        return response()->json($paymentMethod);
    }

    /**
     * Fires a real, harmless payment request for this specific channel
     * (harmless in the sense PAY-4 already establishes: no card data
     * touches us, and a created-but-never-completed payment request
     * moves no money) — the same manual curl-based check done during
     * the 2026-07-25 live e2e checkout session, now a proper admin
     * tool. Records the exact outcome so admin doesn't need direct
     * CHIP portal access to know why a channel is rejected.
     *
     * Sends a nominal `customer` (PaymentCustomer) and default
     * `success_return_url`/`failure_return_url` — this is a technical
     * channel probe, not a real checkout, so there's no real customer
     * name/email to use. Admin can still override `channel_properties`
     * per request (e.g. CARDS needs `card_details`, which no default
     * here can supply).
     */
    public function test(Request $request, PaymentMethod $paymentMethod, PaymentGatewayFactory $gatewayFactory): JsonResponse
    {
        $gateway = $gatewayFactory->make($paymentMethod->gateway);

        $channelProperties = array_merge([
            'success_return_url' => url('/'),
            'failure_return_url' => url('/'),
        ], $request->input('channel_properties', []));

        $response = $gateway->createPayment(new PaymentRequest(
            referenceId: 'channel-test-'.Str::ulid(),
            charge: Charge::myr(100),
            country: 'MY',
            channelCode: $paymentMethod->channel_code,
            payableUntil: PaymentMethod::payableUntil($paymentMethod->channel_code),
            channelProperties: $channelProperties,
            description: "Payment Methods channel test: {$paymentMethod->channel_code}",
            customer: new PaymentCustomer(
                referenceId: 'channel-test-customer-'.Str::ulid(),
                givenNames: 'Test Customer',
                // CHIP rejects a purchase without client.email (HTTP 400).
                email: 'channel-test@pekangame.space',
            ),
            verifyChannel: true,
            clientIp: request()->ip(),
            userAgent: request()->userAgent(),
        ));

        $paymentMethod->update([
            'last_tested_at' => now(),
            'last_test_result' => $response->success
                ? 'success'
                : "failed: [{$response->errorCode}] {$response->errorMessage}",
        ]);
        Cache::forget(self::CACHE_KEY);

        return response()->json($paymentMethod->fresh());
    }

    /**
     * ADR-022 2026-12-19 Fiuu addendum, decision 20: a real RM1 payment for
     * this channel, opened in a new tab so the founder sees where the
     * customer lands, without paying. Its reference matches no record, so a
     * payment made by mistake raises the "not applied" alert.
     */
    public function preview(PaymentMethod $paymentMethod, PaymentGatewayFactory $gatewayFactory): JsonResponse
    {
        $reference = 'TEST'.Str::upper(Str::random(12));
        $response = $gatewayFactory->make($paymentMethod->gateway)->createPayment(new PaymentRequest(
            referenceId: $reference,
            charge: Charge::myr(100),
            country: 'MY',
            channelCode: $paymentMethod->channel_code,
            payableUntil: PaymentMethod::payableUntil($paymentMethod->channel_code),
            channelProperties: ['success_return_url' => url('/'), 'failure_return_url' => url('/')],
            description: "Payment Methods preview: {$paymentMethod->channel_code}",
            customer: new PaymentCustomer(referenceId: $reference, givenNames: 'Test Customer', email: 'channel-test@pekangame.space'),
            customerReference: $reference,
            returnUrl: url('/'),
            clientIp: request()->ip(),
            userAgent: request()->userAgent(),
        ));
        $url = $response->success ? ($response->data['actions'][0]['value'] ?? null) : null;

        return $url === null
            ? response()->json(['message' => $response->success ? 'This channel has no page to open.' : "[{$response->errorCode}] {$response->errorMessage}"], 422)
            : response()->json(['url' => $url]);
    }
}
