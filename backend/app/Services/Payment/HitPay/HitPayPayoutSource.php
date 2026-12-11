<?php

namespace App\Services\Payment\HitPay;

use App\Services\Accounting\ParsedSettlementTransaction;
use App\Services\Accounting\PayoutCharges;
use App\Services\Accounting\PayoutSource;
use App\Services\Accounting\ReportedPayout;
use App\Services\Accounting\UnrecordablePayoutException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * ADR-022 2026-12-10 addendum: HitPay's payouts, read from `GET /v1/payouts`,
 * `GET /v1/payouts/{id}/charges` and `GET /v1/balances`.
 *
 * - Both lists page only by `meta.next_cursor`; a `page` parameter is ignored
 *   and returns page 1 again (tested on production, decision 6).
 * - A payout is one Malaysia sales day; its `amount` is what reaches the bank.
 *   Its status is `paid` about a day after the money is on the statement.
 * - A charge's fee is `fixed_fee` + `discount_fee`; its `net_amount` ignores a
 *   waived fee, so the row's net is worked out here as amount less fee.
 */
final class HitPayPayoutSource implements PayoutSource
{
    /**
     * Each list allows its own page sizes (read on production, 2026-12-10):
     * payouts 5, 10, 20, 25, 50, 100 or 1000; charges 10, 15, 20, 25, 40, 50,
     * 75 or 99. Any other value is a 422.
     */
    private const PAYOUTS_PER_PAGE = 100;

    private const CHARGES_PER_PAGE = 99;

    /** A runaway cursor stops here rather than looping. */
    private const MAX_PAGES = 100;

    public function __construct(private readonly HitPayCredentials $credentials) {}

    public function isConfigured(): bool
    {
        return $this->credentials->resolve()['api_key'] !== '';
    }

    public function payouts(Carbon $since): array
    {
        $payouts = [];
        foreach ($this->pages('/v1/payouts', self::PAYOUTS_PER_PAGE) as $page) {
            $older = false;
            foreach ($page as $payout) {
                $createdAt = Carbon::parse((string) $payout['created_at']);
                if ($createdAt->lt($since)) {
                    $older = true;

                    continue;
                }
                $payouts[] = new ReportedPayout(
                    externalId: (string) $payout['id'],
                    currency: strtoupper((string) ($payout['currency'] ?? '')),
                    amountSen: HitPayGateway::sen($payout['amount'] ?? null),
                    status: (string) ($payout['status'] ?? ''),
                    isPaid: ($payout['status'] ?? '') === 'paid',
                    arrivalDate: empty($payout['arrival_date']) ? null : Carbon::parse((string) $payout['arrival_date']),
                    createdAt: $createdAt,
                );
            }
            // Newest first: once a page reaches back past `$since`, older pages hold nothing wanted.
            if ($older) {
                break;
            }
        }

        return $payouts;
    }

    /** HitPay pays out only from RM5 (2026-12-05 addendum). */
    public function payoutMinimumSen(): int
    {
        return 500;
    }

    public function balanceSen(): ?int
    {
        $response = $this->client()->get('/v1/balances');
        if (! $response->successful()) {
            throw new RuntimeException("HitPay balances: HTTP {$response->status()}");
        }
        $myr = collect($response->json() ?? [])->first(fn ($b) => strtolower((string) ($b['currency'] ?? '')) === 'myr');

        if ($myr === null) {
            return null;
        }
        $available = HitPayGateway::sen($myr['wallets']['available'] ?? 0);
        $pending = HitPayGateway::sen($myr['wallets']['pending'] ?? 0);

        return $available === null || $pending === null ? null : $available + $pending;
    }

    public function charges(string $externalId, Carbon $bookDate): PayoutCharges
    {
        $raw = [];
        $transactions = [];
        foreach ($this->pages("/v1/payouts/{$externalId}/charges", self::CHARGES_PER_PAGE) as $page) {
            $raw[] = $page;
            foreach ($page as $charge) {
                $id = (string) ($charge['id'] ?? '');
                if (strtolower((string) ($charge['currency'] ?? '')) !== 'myr') {
                    throw new UnrecordablePayoutException("Charge {$id} is in ".strtoupper((string) ($charge['currency'] ?? '?')).', not MYR.');
                }
                $amount = HitPayGateway::sen($charge['amount'] ?? null);
                $fixed = HitPayGateway::sen($charge['fixed_fee'] ?? 0);
                $discount = HitPayGateway::sen($charge['discount_fee'] ?? 0);
                if ($amount === null || $fixed === null || $discount === null) {
                    throw new UnrecordablePayoutException("Charge {$id} has a negative or unreadable amount or fee.");
                }
                $transactions[] = new ParsedSettlementTransaction(
                    transactionId: $id,
                    paymentRef: (string) ($charge['payment_request_id'] ?? ''),
                    referenceCode: isset($charge['order_reference_number']) ? (string) $charge['order_reference_number'] : null,
                    amountSen: $amount,
                    feeSen: $fixed + $discount,
                    netAmountSen: $amount - $fixed - $discount,
                    // `payment_method` is an object (`name`: touch_n_go) on production; a plain string is read too.
                    acquirer: (string) (is_array($charge['payment_method'] ?? null) ? ($charge['payment_method']['name'] ?? 'hitpay') : ($charge['payment_method'] ?? 'hitpay')),
                    settledOn: $bookDate,
                );
            }
        }

        if ($transactions === []) {
            throw new UnrecordablePayoutException('The payout lists no charge.');
        }

        return new PayoutCharges($transactions, json_encode(['payout_id' => $externalId, 'charge_pages' => $raw], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    /** @return \Generator<int, list<array<string, mixed>>> */
    private function pages(string $path, int $perPage): \Generator
    {
        $cursor = null;
        for ($i = 0; $i < self::MAX_PAGES; $i++) {
            $response = $this->client()->get($path, array_filter(['per_page' => $perPage, 'cursor' => $cursor]));
            if (! $response->successful()) {
                throw new RuntimeException("HitPay {$path}: HTTP {$response->status()}");
            }
            yield $response->json('data') ?? [];
            $cursor = $response->json('meta.next_cursor');
            if ($cursor === null || $cursor === '') {
                return;
            }
        }

        throw new RuntimeException("HitPay {$path}: more than ".self::MAX_PAGES.' pages.');
    }

    private function client(): PendingRequest
    {
        $credentials = $this->credentials->resolve();

        return Http::baseUrl(rtrim($credentials['api_url'], '/'))
            ->withHeaders(['X-BUSINESS-API-KEY' => $credentials['api_key'], 'X-Requested-With' => 'XMLHttpRequest'])
            ->acceptJson()
            ->timeout((int) config('services.hitpay.timeout'))
            ->connectTimeout((int) config('services.hitpay.connect_timeout'));
    }
}
