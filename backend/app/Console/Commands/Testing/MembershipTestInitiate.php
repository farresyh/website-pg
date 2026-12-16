<?php

namespace App\Console\Commands\Testing;

use App\Models\MembershipCheckoutAttempt;
use App\Services\Membership\MembershipSubscriptionService;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use App\Services\Region\Region;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Request;

/**
 * Test-only helper for MembershipCheckoutResumeConcurrencyTest (ADR-022
 * 2026-12-04 addendum, decision 16), same pattern as CheckoutTestResume:
 * a separate OS process replays one attempt's idempotency key, and the
 * fake gateway appends a line to `callsFile` on every createPayment().
 */
#[Signature('app:membership-test-initiate {attemptId} {callsFile} {resultFile}')]
#[Description('Test-only: replay a membership attempt and write its payment_ref to a result file.')]
class MembershipTestInitiate extends Command
{
    public function handle(): int
    {
        $attempt = MembershipCheckoutAttempt::query()->findOrFail((int) $this->argument('attemptId'));
        $callsFile = $this->argument('callsFile');
        $resultFile = $this->argument('resultFile');

        app()->instance("payment-gateway.{$attempt->gateway}", new class($callsFile) implements PaymentGateway
        {
            public function __construct(private readonly string $callsFile) {}

            public function createPayment(PaymentRequest $request): PaymentResponse
            {
                file_put_contents($this->callsFile, "call\n", FILE_APPEND | LOCK_EX);
                usleep(300_000); // hold the lock long enough for the other process to arrive

                return PaymentResponse::success([
                    'payment_request_id' => 'pr-membership-race-test',
                    'actions' => [['type' => 'REDIRECT', 'value' => 'https://pay.example/ms']],
                ]);
            }

            public function getPayment(string $paymentRequestId): PaymentResponse
            {
                throw new \RuntimeException('not used in this test');
            }

            public function cancelPayment(string $paymentRequestId): PaymentResponse
            {
                return $this->getPayment($paymentRequestId);
            }

            public function verifyWebhookSignature(Request $request): bool
            {
                throw new \RuntimeException('not used in this test');
            }

            public function parseWebhookEvent(array $payload): PaymentWebhookEvent
            {
                throw new \RuntimeException('not used in this test');
            }
        });

        try {
            $result = app(MembershipSubscriptionService::class)->initiate(
                $attempt->affiliate_id, $attempt->email, $attempt->membership_plan_id, $attempt->channel_code, [], $attempt->idempotency_key, Region::MY,
            );
            file_put_contents($resultFile, $result->payment_ref ?? 'null');
        } catch (\Throwable $e) {
            file_put_contents($resultFile, 'error: '.get_class($e).': '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
