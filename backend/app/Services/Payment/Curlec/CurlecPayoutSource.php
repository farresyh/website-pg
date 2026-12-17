<?php

namespace App\Services\Payment\Curlec;

use App\Services\Accounting\ParsedSettlementTransaction;
use App\Services\Accounting\PayoutCharges;
use App\Services\Accounting\PayoutSource;
use App\Services\Accounting\ReportedPayout;
use App\Services\Accounting\UnrecordablePayoutException;
use App\Services\Payment\Charge;
use App\Support\MalaysiaTime;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * ADR-022 2026-12-11 Curlec addendum, decision 17 (PR B): Curlec's
 * settlements, read from `GET /v1/settlements`, `GET /v1/settlements/{id}`,
 * `GET /v1/settlements/recon/combined` and `GET /v1/balance`.
 *
 * - A settlement is a payout, paid once `processed`. Its date is its
 *   `created_at` as a Malaysia date: Curlec settles at 1 PM and both
 *   December 2026 settlements reached Maybank that same day (founder,
 *   2026-12-17). Near a month end the founder still confirms the bank date
 *   (`GatewayPayoutSyncService::needsBankDate()`).
 * - Amounts are integer sen; Curlec charges MYR only.
 * - A row's `fee` already includes `tax` (decision 16), and its `credit` is
 *   `amount` less `fee`; a row that says otherwise is never guessed.
 * - Only `payment` rows are recorded: a refund, adjustment or transfer makes
 *   the payout unrecordable until the founder looks.
 */
final class CurlecPayoutSource implements PayoutSource
{
    /** `count` limits, read on production 2026-12-17. */
    private const SETTLEMENTS_PER_PAGE = 100;

    private const RECON_PER_PAGE = 1000;

    /** A runaway page loop stops here rather than looping. */
    private const MAX_PAGES = 100;

    public function __construct(private readonly CurlecCredentials $credentials) {}

    public function isConfigured(): bool
    {
        $credentials = $this->credentials->resolve();

        return $credentials['key_id'] !== '' && $credentials['key_secret'] !== '';
    }

    public function payouts(Carbon $since): array
    {
        $payouts = [];
        foreach ($this->pages('/v1/settlements', self::SETTLEMENTS_PER_PAGE, ['from' => $since->getTimestamp()]) as $page) {
            foreach ($page as $settlement) {
                $createdAt = Carbon::createFromTimestamp((int) $settlement['created_at'], 'UTC');
                $payouts[] = new ReportedPayout(
                    externalId: (string) $settlement['id'],
                    currency: strtoupper((string) ($settlement['currency'] ?? 'MYR')),
                    amountSen: self::sen($settlement['amount'] ?? null),
                    status: (string) ($settlement['status'] ?? ''),
                    isPaid: $this->isPaidStatus((string) ($settlement['status'] ?? '')),
                    arrivalDate: self::malaysiaDate($createdAt),
                    createdAt: $createdAt,
                );
            }
        }

        return $payouts;
    }

    /** A settlement is `created`, then `processed` once sent to the bank (or `failed`). */
    public function isPaidStatus(string $status): bool
    {
        return $status === 'processed';
    }

    /** Curlec settles whatever it holds; there is no minimum (decision 18). */
    public function payoutMinimumSen(): int
    {
        return 0;
    }

    public function balanceSen(): ?int
    {
        $response = $this->client()->get('/v1/balance');
        if (! $response->successful()) {
            throw new RuntimeException("Curlec balance: HTTP {$response->status()}");
        }

        return strtoupper((string) $response->json('currency')) === 'MYR' ? self::sen($response->json('balance')) : null;
    }

    public function charges(string $externalId, Carbon $bookDate): PayoutCharges
    {
        $settlement = $this->client()->get('/v1/settlements/'.rawurlencode($externalId));
        if (! $settlement->successful()) {
            throw new RuntimeException("Curlec /v1/settlements/{$externalId}: HTTP {$settlement->status()}");
        }
        // The recon report is asked by the settlement's own day, not the book date (a confirmed bank date may differ).
        $day = self::malaysiaDate(Carbon::createFromTimestamp((int) $settlement->json('created_at'), 'UTC'));

        $raw = [];
        $transactions = [];
        foreach ($this->pages('/v1/settlements/recon/combined', self::RECON_PER_PAGE, ['year' => $day->year, 'month' => $day->month, 'day' => $day->day]) as $page) {
            $own = array_values(array_filter($page, fn (array $row) => ($row['settlement_id'] ?? null) === $externalId));
            if ($own !== []) {
                $raw[] = $own;
            }
            foreach ($own as $row) {
                $transactions[] = $this->transaction($row, $bookDate);
            }
        }

        if ($transactions === []) {
            throw new UnrecordablePayoutException('The settlement lists no payment in its recon report.');
        }

        return new PayoutCharges($transactions, json_encode(['settlement' => $settlement->json(), 'recon_rows' => $raw], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    /** @param  array<string, mixed>  $row */
    private function transaction(array $row, Carbon $bookDate): ParsedSettlementTransaction
    {
        $id = (string) ($row['entity_id'] ?? '');
        $type = (string) ($row['type'] ?? '');
        if ($type !== 'payment') {
            throw new UnrecordablePayoutException("Row {$id} is a {$type}, not a payment: look at it in Curlec's dashboard.");
        }
        $currency = strtoupper((string) ($row['currency'] ?? ''));
        $amount = self::sen($row['amount'] ?? null);
        $fee = self::sen($row['fee'] ?? null);
        $credit = self::sen($row['credit'] ?? null);
        if ($currency !== 'MYR' || $amount === null || $fee === null || $credit === null) {
            throw new UnrecordablePayoutException("Row {$id} has a negative or unreadable amount, fee, credit or currency.");
        }
        if ($credit !== $amount - $fee) {
            throw new UnrecordablePayoutException("Row {$id}: credit {$credit} is not amount {$amount} less fee {$fee}.");
        }

        return new ParsedSettlementTransaction(
            transactionId: $id,
            // Empty when Curlec leaves it out: the sync then matches by our receipt (decision 17).
            paymentRef: (string) ($row['order_id'] ?? ''),
            referenceCode: isset($row['order_receipt']) ? (string) $row['order_receipt'] : null,
            amountSen: $amount,
            feeSen: $fee,
            netAmountSen: $credit,
            acquirer: (string) ($row['method'] ?? 'curlec'),
            settledOn: $bookDate,
            charged: Charge::myr($amount),
        );
    }

    /**
     * Pages by `skip`, stepping by the rows each page actually held, until an
     * empty page: a server cap below `count` then costs a request, never a row.
     *
     * @param  array<string, int>  $query
     * @return \Generator<int, list<array<string, mixed>>>
     */
    private function pages(string $path, int $perPage, array $query): \Generator
    {
        $skip = 0;
        for ($i = 0; $i < self::MAX_PAGES; $i++) {
            $response = $this->client()->get($path, $query + ['count' => $perPage, 'skip' => $skip]);
            if (! $response->successful()) {
                throw new RuntimeException("Curlec {$path}: HTTP {$response->status()}");
            }
            $items = $response->json('items') ?? [];
            if ($items === []) {
                return;
            }
            yield $items;
            $skip += count($items);
        }

        throw new RuntimeException("Curlec {$path}: more than ".self::MAX_PAGES.' pages.');
    }

    private static function sen(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function malaysiaDate(Carbon $instant): Carbon
    {
        return $instant->copy()->setTimezone(MalaysiaTime::TIMEZONE)->startOfDay();
    }

    private function client(): PendingRequest
    {
        $credentials = $this->credentials->resolve();

        return Http::baseUrl(rtrim($credentials['api_url'], '/'))
            ->withBasicAuth($credentials['key_id'], $credentials['key_secret'])
            ->acceptJson()
            ->timeout((int) config('services.curlec.timeout'))
            ->connectTimeout((int) config('services.curlec.connect_timeout'));
    }
}
