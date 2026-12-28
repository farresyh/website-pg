<?php

namespace App\Models\Concerns;

use App\Models\SandboxOrder;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Order\PlacedVia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** ADR-160: what Order knows about being a test order. */
trait KnowsTestOrders
{
    /** ADR-160 decision 5: every order but the test ones. RealOrderReadersTest holds each reader to it. */
    public function scopeReal(Builder $query): Builder
    {
        return $query->where('is_test', false);
    }

    /** ADR-160 decision 1: what this test order plays; null on a real order. */
    public function sandbox(): HasOne
    {
        return $this->hasOne(SandboxOrder::class);
    }

    /**
     * Where an order's refund can be: the real balance or the test one. The
     * entry names its order, and an order only ever has one of the two.
     *
     * @return list<string>
     */
    private static function refundOwnerTypes(): array
    {
        return [LedgerOwnerType::ResellerWallet->value, LedgerOwnerType::ResellerTestWallet->value];
    }

    /**
     * ADR-161: what a Reseller API key may see. A live key: every live order of
     * the account, from any channel. A test key: only what a test key placed,
     * not the test orders we made for this account ourselves.
     */
    public function scopeOfResellerApi(Builder $query, int $resellerId, bool $isTest): Builder
    {
        $query->where('wallet_reseller_id', $resellerId);

        return $isTest ? $query->partnerTest() : $query->real();
    }

    /** ADR-161: a test order placed with a partner's own test key. */
    public function scopePartnerTest(Builder $query): Builder
    {
        return $query->where('is_test', true)->where('placed_via', PlacedVia::ResellerApi->value);
    }
}
