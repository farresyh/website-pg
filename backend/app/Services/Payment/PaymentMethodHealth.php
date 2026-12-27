<?php

namespace App\Services\Payment;

use App\Http\Controllers\Middleware\PaymentMethodController;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\RegionSetting;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Order\PaymentStatus;
use App\Services\Region\Region;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * ADR-154 2026-12-27 addendum: whether each foreign method can start a
 * payment. A method that can't is hidden (`down_since`) and comes back by
 * itself; `is_active` stays the founder's switch and is never written here.
 *
 * - The check is the customer's own request on that method (`verifyChannel`,
 *   the same as the Middleware Test), created and removed.
 * - Each watched method is checked once a day from 06:05, on every run while
 *   its last check failed, and when a customer's payment could not start
 *   since the last check. A normal day leaves one unpaid request per method.
 * - Two failures in a row hide it (a customer's counts as one); one success
 *   shows it again.
 * - Watched: an active method in the currency of a region that is on.
 *   Malaysia's are not: their gateways can't all remove a test request.
 */
final class PaymentMethodHealth
{
    private const FAILURES_TO_HIDE = 2;

    /** 100.00 in the method's currency: above every foreign method's own minimum. */
    private const TEST_AMOUNT_MINOR = 10000;

    public function __construct(
        private readonly PaymentGatewayFactory $gateways,
        private readonly BackupFailureAlerter $alerter,
    ) {}

    public function run(CarbonImmutable $now): void
    {
        foreach (PaymentMethod::query()->where('is_active', true)->whereIn('currency', $this->watchedCurrencies())->orderBy('id')->get() as $method) {
            $customerFailed = $this->customerCouldNotPay($method, $now);
            if ($customerFailed || $method->failed_checks > 0 || $this->dailyCheckIsDue($method, $now)) {
                $this->check($method, $customerFailed);
            }
        }
    }

    /** One check, recorded. The Middleware Test runs it too, for any method; only a watched one is ever hidden. */
    public function check(PaymentMethod $method, bool $customerFailed = false, array $channelProperties = []): PaymentResponse
    {
        try {
            $response = $this->gateways->make($method->gateway)->createPayment($this->testRequest($method, $channelProperties));
        } catch (Throwable $e) {
            report($e);
            $response = PaymentResponse::failure('no_answer', Str::limit($e->getMessage(), 150));
        }

        $this->record($method, $response, $customerFailed);

        return $response;
    }

    private function record(PaymentMethod $method, PaymentResponse $response, bool $customerFailed): void
    {
        $result = $response->success ? 'success' : "failed: [{$response->errorCode}] {$response->errorMessage}";

        $wasDown = DB::transaction(function () use ($method, $response, $customerFailed, $result): bool {
            $locked = PaymentMethod::query()->lockForUpdate()->findOrFail($method->id);
            $wasDown = $locked->down_since !== null;
            $values = ['last_tested_at' => now(), 'last_test_result' => Str::limit($result, 250)];

            if ($response->success) {
                $values += ['failed_checks' => 0, 'down_since' => null];
            } elseif (in_array($locked->currency, $this->watchedCurrencies(), true)) {
                $failures = min($locked->failed_checks + ($customerFailed ? 2 : 1), 1000);
                $values += ['failed_checks' => $failures, 'down_since' => $locked->down_since ?? ($failures >= self::FAILURES_TO_HIDE ? now() : null)];
            }
            $locked->update($values);

            return $wasDown;
        });

        $method->refresh();
        $isDown = $method->down_since !== null;
        PaymentMethodController::forgetListCache();

        if ($isDown !== $wasDown) {
            PaymentMethodController::forgetCaches();
            $isDown ? $this->alertDown($method, $result) : $this->alertUp($method);
        }
    }

    private function alertDown(PaymentMethod $method, string $result): void
    {
        $left = PaymentMethod::query()->offered(PaymentSurface::Storefront, $method->currency)->pluck('label')->all();
        $rest = $left === []
            ? "No other {$method->currency} method works, so customers there cannot pay now."
            : 'Customers there can still pay with '.implode(', ', $left).'.';

        $this->alerter->alert("{$method->label} is down and hidden", "{$method->label} could not start a payment ({$result}). {$rest} It is checked every 15 minutes and comes back by itself.", 'Payments');
    }

    private function alertUp(PaymentMethod $method): void
    {
        $this->alerter->alert("{$method->label} works again", "{$method->label} started a test payment and is offered to customers again.", 'Payments');
    }

    /** @return list<string> */
    private function watchedCurrencies(): array
    {
        return RegionSetting::query()->where('quote_source', '!=', RegionSetting::SOURCE_OFF)->pluck('region')
            ->map(fn (string $region) => Region::from($region)->currency())
            ->reject(fn (string $currency) => $currency === Region::MY->currency())->values()->all();
    }

    private function dailyCheckIsDue(PaymentMethod $method, CarbonImmutable $now): bool
    {
        $now = $now->setTimezone(MalaysiaTime::TIMEZONE);
        $due = $now->setTime(6, 5);
        $due = $now->lessThan($due) ? $due->subDay() : $due;

        return $method->last_tested_at === null || $method->last_tested_at->lessThan($due);
    }

    /** An order on this method since the last check that never got a payment: the gateway refused it or gave no answer. */
    private function customerCouldNotPay(PaymentMethod $method, CarbonImmutable $now): bool
    {
        // A minute's grace: a checkout still waiting for the gateway has no payment yet either.
        return Order::query()->where('channel_code', $method->channel_code)->whereNull('payment_ref')
            // A voucher that covered everything is Paid with no payment.
            ->where('payment_status', '!=', PaymentStatus::Paid->value)
            ->where('created_at', '>', $method->last_tested_at ?? $now->subDay())
            ->where('created_at', '<=', $now->subMinute())->exists();
    }

    /** @param  array<string, mixed>  $channelProperties */
    private function testRequest(PaymentMethod $method, array $channelProperties): PaymentRequest
    {
        $isMyr = $method->currency === Region::MY->currency();
        $amount = min(max(self::TEST_AMOUNT_MINOR, $method->min_order_minor), $method->max_order_minor ?? PHP_INT_MAX);

        return new PaymentRequest(
            referenceId: 'channel-test-'.Str::ulid(),
            charge: $isMyr ? Charge::myr(100) : new Charge($method->currency, $amount),
            country: (Region::fromCurrency($method->currency) ?? Region::MY)->value,
            channelCode: $method->channel_code,
            payableUntil: PaymentMethod::payableUntil($method->channel_code),
            channelProperties: array_merge(['success_return_url' => url('/'), 'failure_return_url' => url('/')], $channelProperties),
            description: "Payment Methods channel test: {$method->channel_code}",
            customer: new PaymentCustomer(
                referenceId: 'channel-test-customer-'.Str::ulid(),
                givenNames: 'Test Customer',
                // CHIP rejects a purchase without client.email (HTTP 400).
                email: 'channel-test@pekangame.space',
            ),
            verifyChannel: true,
            clientIp: request()->ip(),
            userAgent: request()->userAgent(),
        );
    }
}
