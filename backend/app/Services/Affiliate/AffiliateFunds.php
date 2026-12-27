<?php

namespace App\Services\Affiliate;

use App\Models\AffiliateSubscription;
use App\Models\Campaign;
use App\Models\EventPromo;
use App\Models\LedgerAccount;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Withdrawal;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Withdrawal\WithdrawalStatus;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * ADR-158 decisions 12–14: what of an affiliate's balance is free to use.
 * The one place the money held for its event promos is computed; it is
 * never stored. A tier fee does not ask here: it may use the whole balance.
 */
final class AffiliateFunds
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AffiliateTierFeeService $fees,
    ) {}

    /**
     * Decision 26: the first statement of the caller's transaction, before
     * anything is read, or MySQL's REPEATABLE READ keeps the old balance.
     * Lock order: ledger account → the affiliate's promos → their codes. The
     * codes make a checkout that is taking a discount right now finish first.
     */
    public function lock(int $affiliateId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('AffiliateFunds::lock() must run inside a transaction.');
        }

        LedgerAccount::query()
            ->where('owner_type', LedgerOwnerType::Affiliate->value)
            ->where('owner_id', $affiliateId)
            ->lockForUpdate()
            ->firstOrFail();

        $promoIds = $this->promosOf($affiliateId)->lockForUpdate()->pluck('id');

        if ($promoIds->isNotEmpty()) {
            PromoCode::query()->whereIn('campaign_id', $promoIds)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    /**
     * Balance less open tickets, the money held for promos, and the tier
     * fees due before the next payout. Negative when the balance no longer
     * covers them.
     */
    public function availableSen(int $affiliateId): int
    {
        $now = CarbonImmutable::now(MalaysiaTime::TIMEZONE);
        $subscription = AffiliateSubscription::query()->where('affiliate_id', $affiliateId)->first();

        // Approved tickets are already out of the balance (the debit is written at approve).
        $openTickets = (int) Withdrawal::query()
            ->where('owner_type', LedgerOwnerType::Affiliate->value)
            ->where('owner_id', $affiliateId)
            ->where('status', WithdrawalStatus::Pending->value)
            ->sum('amount');

        return $this->ledger->balance(LedgerOwnerType::Affiliate, $affiliateId)
            - $openTickets
            - $this->heldSen($affiliateId)
            - ($subscription === null ? 0 : $this->fees->feesDueBetween($subscription, $now, $now->startOfMonth()->addMonthNoOverflow()));
    }

    /** Decision 13: the one refusal of a change that needs more than is available; `$field` is the form's. */
    public static function refuseAbove(int $neededSen, int $availableSen, string $field): void
    {
        if ($neededSen > $availableSen) {
            throw ValidationException::withMessages([$field => [sprintf(
                'This needs RM%s of the affiliate\'s balance, and only RM%s is available after payouts, event promos and tier fees.',
                number_format($neededSen / 100, 2),
                number_format(max(0, $availableSen) / 100, 2),
            )]]);
        }
    }

    /** Every promo this affiliate pays for: what its orders may still take from the balance. */
    public function heldSen(int $affiliateId): int
    {
        return $this->heldFor($this->promosOf($affiliateId)->with('code')->get())->sum();
    }

    /**
     * Per promo, the larger of budget and used while open, only what is used
     * once closed; less what delivered or settled orders already took from
     * the balance. A `reserved` redemption has not reached the ledger yet;
     * every other one has, for the part it kept.
     *
     * @param  Collection<int, EventPromo>  $promos
     * @return Collection<int, int> by promo id
     */
    public function heldFor(Collection $promos): Collection
    {
        $usage = PromoCodeRedemption::usageOf($promos->pluck('code.id'));

        return $promos->mapWithKeys(function (EventPromo $promo) use ($usage) {
            if (! $promo->isPaidByAffiliate()) {
                return [$promo->id => 0];
            }

            ['used' => $used, 'reserved' => $reserved] = $usage[$promo->code->id];
            $taken = $used - $reserved;

            return [$promo->id => ($promo->isOpen() ? max($promo->code->budget_sen, $used) : $used) - $taken];
        });
    }

    /** @return Builder<EventPromo> */
    private function promosOf(int $affiliateId): Builder
    {
        return EventPromo::query()
            ->where('affiliate_id', $affiliateId)
            ->where('funded_by', Campaign::FUNDED_BY_AFFILIATE)
            ->orderBy('id');
    }
}
