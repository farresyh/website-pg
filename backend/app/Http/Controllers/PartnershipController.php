<?php

namespace App\Http\Controllers;

use App\Models\PartnerApplication;
use App\Models\PlatformSettings;
use App\Models\ResellerTier;
use App\Services\PartnerApplication\PartnerApplicationDocuments;
use App\Services\Reseller\PublicResellerPriceListService;
use App\Support\StorefrontBrand;
use App\Support\StorefrontRegion;
use Illuminate\Http\JsonResponse;

/**
 * ADR-133 2026-12-28 addendum: the facts on the public partnership page, each
 * read from where sign-up itself reads it, so the page cannot promise what the
 * form does not do. Guest-callable. `tiers: []` means the page is off, as on
 * the price list; a null `apply_url` means it is on and sign-ups are closed.
 */
class PartnershipController extends Controller
{
    private const SAMPLE_PACKAGES = 6;

    public function __construct(
        private readonly StorefrontBrand $brand,
        private readonly StorefrontRegion $region,
        private readonly PublicResellerPriceListService $priceList,
    ) {}

    public function index(): JsonResponse
    {
        $tiers = ResellerTier::query()->offeredAtSignUp()->get(['id', 'name', 'markup_percent', 'self_serve_first_topup_sen']);

        if (! $this->brand->get()->recruitsResellersIn($this->region->region()) || $tiers->isEmpty()) {
            return response()->json(['tiers' => []]);
        }

        return response()->json([
            // Name and first payment only: a tier's markup is never public.
            'tiers' => $tiers->map(fn (ResellerTier $t) => ['id' => $t->id, 'name' => $t->name, 'first_topup_sen' => $t->self_serve_first_topup_sen])->values()->all(),
            'samples' => $this->priceList->samples($tiers, self::SAMPLE_PACKAGES),
            'documents' => [
                'individual' => PartnerApplicationDocuments::REQUIRED[PartnerApplication::TYPE_INDIVIDUAL],
                'company' => PartnerApplicationDocuments::REQUIRED[PartnerApplication::TYPE_COMPANY],
            ],
            'apply_url' => PlatformSettings::current()->partner_applications_open ? rtrim((string) config('services.onboarding.url'), '/').'/apply' : null,
            'login_url' => rtrim((string) config('services.reseller_portal.url'), '/').'/login',
        ]);
    }
}
