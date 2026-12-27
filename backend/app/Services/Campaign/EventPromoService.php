<?php

namespace App\Services\Campaign;

use App\Models\Affiliate;
use App\Models\Campaign;
use App\Models\EventPromo;
use App\Models\PromoCode;
use App\Services\Affiliate\AffiliateFunds;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR-158: the one writer of event promos. Making one, or changing it so
 * that more of an affiliate's balance is held, is refused above what
 * AffiliateFunds says is available. Redeeming a code is CampaignService's.
 */
final class EventPromoService
{
    private const CODE_TERMS = ['discount_percent', 'budget_sen', 'max_discount_sen', 'min_order_sen', 'starts_at', 'ends_at'];

    public function __construct(
        private readonly AffiliateFunds $funds,
        private readonly LedgerService $ledger,
    ) {}

    /** Decision 9: who would pay for a promo made on this brand today. */
    public static function affiliatePays(Affiliate $brand): bool
    {
        return ! $brand->is_owned;
    }

    /**
     * @param  array{name: string, code: string, discount_percent: float|string, budget_sen: int, starts_at: string, ends_at: string, max_discount_sen?: ?int, min_order_sen?: ?int, agreement_note?: ?string}  $data
     */
    public function create(Affiliate $brand, array $data, ?int $adminId = null): EventPromo
    {
        // Decision 9: read once here; flipping `is_owned` later changes no running promo.
        $paidByAffiliate = self::affiliatePays($brand);
        $this->assertWindow($data['starts_at'], $data['ends_at']);

        if ($paidByAffiliate && blank($data['agreement_note'] ?? null)) {
            throw ValidationException::withMessages(['agreement_note' => ['Write how the affiliate agreed: its balance pays for this promo.']]);
        }

        return $this->holding($brand->id, $paidByAffiliate, function () use ($brand, $data, $paidByAffiliate, $adminId) {
            $promo = EventPromo::query()->create([
                'affiliate_id' => $brand->id,
                'funded_by' => $paidByAffiliate ? Campaign::FUNDED_BY_AFFILIATE : Campaign::FUNDED_BY_PLATFORM,
                'name' => $data['name'],
                'agreement_note' => $data['agreement_note'] ?? null,
                'created_by' => $adminId,
            ]);
            $promo->code()->create([...Arr::only($data, self::CODE_TERMS), 'code' => PromoCode::normalise($data['code']), 'is_active' => true]);

            return $promo;
        });
    }

    /**
     * Name, budget, dates and limits of an open promo; its percentage only
     * until the first redemption (ADR-118 V17). A closed promo stays closed.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(EventPromo $promo, array $data): EventPromo
    {
        return $this->holding($promo->affiliate_id, $promo->isPaidByAffiliate(), function () use ($promo, $data) {
            $code = PromoCode::query()->where('campaign_id', $promo->id)->lockForUpdate()->firstOrFail();
            $promo->refresh();

            if (! $promo->isOpen()) {
                throw ValidationException::withMessages(['promo' => ['This promo has ended. Make a new one with a new code.']]);
            }

            if (isset($data['discount_percent'])
                && (float) $data['discount_percent'] !== (float) $code->discount_percent
                && $code->redemptions()->exists()) {
                throw ValidationException::withMessages(['discount_percent' => ['This code has been used, so its percentage is fixed. Make a new promo for a new offer.']]);
            }

            $code->fill(Arr::only($data, self::CODE_TERMS));
            $this->assertWindow($code->starts_at, $code->ends_at);
            $code->save();
            $promo->update(Arr::only($data, ['name']));

            return $promo;
        });
    }

    /** Decision 5: ends it now. An unpaid order keeps its share until it is paid or expires. */
    public function end(EventPromo $promo): EventPromo
    {
        return DB::transaction(function () use ($promo) {
            // The code goes off too: a checkout waiting on this row must see the end on the row itself.
            $code = PromoCode::query()->where('campaign_id', $promo->id)->lockForUpdate()->firstOrFail();
            $code->update(['is_active' => false]);
            $promo->refresh();
            $promo->update(['ended_at' => $promo->ended_at ?? now()]);

            return $promo->refresh();
        });
    }

    /**
     * Runs one change under the affiliate's lock and refuses it when it holds
     * more than was available before it. A change that holds the same or less
     * always passes, even when the balance has since fallen.
     *
     * @param  Closure(): EventPromo  $change
     */
    private function holding(int $affiliateId, bool $paidByAffiliate, Closure $change): EventPromo
    {
        if (! $paidByAffiliate) {
            return DB::transaction(fn () => $change()->refresh());
        }

        // A balance can come from credits alone, with no account row to lock; openAccount() is idempotent.
        $this->ledger->openAccount(LedgerOwnerType::Affiliate, $affiliateId);

        return DB::transaction(function () use ($affiliateId, $change) {
            $this->funds->lock($affiliateId);
            $available = $this->funds->availableSen($affiliateId);
            $heldBefore = $this->funds->heldSen($affiliateId);

            $promo = $change();
            $more = $this->funds->heldSen($affiliateId) - $heldBefore;

            if ($more > 0 && $more > $available) {
                throw ValidationException::withMessages(['budget_sen' => [sprintf(
                    'This needs RM%s of the affiliate\'s balance, and only RM%s is available after payouts, other promos and tier fees.',
                    number_format($more / 100, 2),
                    number_format(max(0, $available) / 100, 2),
                )]]);
            }

            return $promo->refresh();
        });
    }

    private function assertWindow(mixed $startsAt, mixed $endsAt): void
    {
        $end = CarbonImmutable::parse($endsAt);

        if ($end->lte(CarbonImmutable::parse($startsAt)) || $end->isPast()) {
            throw ValidationException::withMessages(['ends_at' => ['The end must be after the start and in the future.']]);
        }
    }
}
