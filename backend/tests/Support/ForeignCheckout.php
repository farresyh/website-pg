<?php

namespace Tests\Support;

use App\Models\FxQuote;
use App\Models\RegionSetting;
use App\Services\Campaign\CampaignService;
use App\Services\Checkout\CheckoutRequest;
use App\Services\Checkout\CheckoutService;
use App\Services\Membership\MembershipQuotaService;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Order\OrderFactory;
use App\Services\Order\OrderNumberService;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use App\Services\Pricing\CheckoutTotalService;
use App\Services\Pricing\FeeRounding;
use App\Services\Pricing\MembershipPricingService;
use App\Services\Pricing\OrderPricingResolver;
use App\Services\Pricing\PaymentMethodFeeConfig;
use App\Services\Pricing\PricingService;
use App\Services\Region\Region;
use App\Services\Voucher\VoucherService;
use App\Support\StorefrontBrand;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/** ADR-154 (PR 4b, PR 5a): a foreign checkout through the real service, with a quote and a fake gateway. */
trait ForeignCheckout
{
    /** HitPay's SGD mid of 2026-12-13 (the quote addendum's worked example). */
    protected const SGD_PER_MYR = '0.3107596386';

    protected const PHP_PER_MYR = '15.3486689053';

    protected function quote(string $currency, string $localPerMyr): FxQuote
    {
        // A quote is published only from a source that is on (FxQuote::current() reads none while off).
        RegionSetting::query()->whereKey(Region::fromCurrency($currency)->value)->update(['quote_source' => RegionSetting::SOURCE_HITPAY_PROBE]);

        return FxQuote::query()->create([
            'currency' => $currency,
            'local_per_myr' => $localPerMyr,
            'source' => 'hitpay_probe',
            'buffer_bps' => 50,
            'valid_from' => now()->subHour(),
            'valid_until' => now()->addDay(),
        ]);
    }

    protected function service(): CheckoutService
    {
        return new CheckoutService(
            new OrderPricingResolver(new PricingService, new MembershipPricingService(new PricingService)),
            new CheckoutTotalService,
            new OrderFactory(new OrderNumberService),
            app(VoucherService::class),
            new MembershipQuotaService,
            new StorefrontBrand,
            new CampaignService,
            app(CustomerNotificationService::class),
        );
    }

    /** PayNow: 0.9%, at least S$0.20, rounded down (HitPay). */
    protected function payNow(): PaymentMethodFeeConfig
    {
        return new PaymentMethodFeeConfig(0.9, 0, FeeRounding::Down, minFeeMinor: 20, currency: 'SGD');
    }

    protected function request(array $overrides = []): CheckoutRequest
    {
        return new CheckoutRequest(...array_merge([
            'customerEmail' => 'buyer@example.com',
            'customerName' => 'Buyer One',
            'customerPhone' => null,
            'playerId' => '123456',
            'serverId' => '1234',
            'costPriceSen' => 900,
            'standardSellingPriceSen' => 1000,
            'packageMarkupPercent' => 0.0,
            'affiliateMarkupPct' => 0.0,
            'paymentFeeConfig' => $this->payNow(),
            'paymentMethod' => 'paynow',
            'paymentGateway' => 'hitpay',
            'channelCode' => 'paynow_a',
            'idempotencyKey' => (string) Str::uuid(),
            'affiliateId' => $this->primaryAffiliate()->id,
            'region' => Region::SG,
        ], $overrides));
    }

    protected function gateway(): PaymentGateway
    {
        return new class implements PaymentGateway
        {
            public ?PaymentRequest $received = null;

            public function createPayment(PaymentRequest $request): PaymentResponse
            {
                $this->received = $request;

                return PaymentResponse::success(['payment_request_id' => 'hp-1']);
            }

            public function getPayment(string $paymentRequestId): PaymentResponse
            {
                throw new RuntimeException('not used');
            }

            public function cancelPayment(string $paymentRequestId): PaymentResponse
            {
                throw new RuntimeException('not used');
            }

            public function verifyWebhookSignature(Request $request): bool
            {
                throw new RuntimeException('not used');
            }

            public function parseWebhookEvent(array $payload): PaymentWebhookEvent
            {
                throw new RuntimeException('not used');
            }
        };
    }
}
