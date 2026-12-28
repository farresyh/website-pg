<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\HeroSlideController as PublicHeroSlideController;
use App\Http\Requests\HeroSlides\SaveHeroSlideRequest;
use App\Http\Requests\HeroSlides\UpdateHeroSlideStatusRequest;
use App\Models\HeroSlide;
use Illuminate\Http\JsonResponse;

/**
 * docs/prd.md §14/§15 backlog: "Hero Banner / Campaign management."
 * Deliberately separate from a future Promotions feature (founder
 * decision, 2026-07-26) — a hero slide is admin-authored marketing
 * copy (image + text + CTA links), never tied to a real Game/Package
 * or a computed price, unlike Promotions' planned "real product, real
 * discounted price" shape.
 *
 * No money field exists on this model, so unlike Games/Packages this
 * controller doesn't need the public-controller split for a
 * secret-field-leakage reason — it's split anyway (see
 * HeroSlideController, the public read-only sibling) to keep the
 * "public routes live in a controller with no admin actions at all"
 * discipline consistent across the codebase.
 *
 * Only the PekanGame set (`HeroSlide::global()`): every brand's slides share
 * the table and the tenant scope does nothing for an admin, so each action
 * names the set itself. A brand's own slide is a 404 here; it is edited in
 * that brand's partner portal, which also cleans up its uploaded file.
 */
class HeroSlideController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            HeroSlide::query()->global()->orderBy('sort_order')->orderBy('id')->get(),
        );
    }

    public function store(SaveHeroSlideRequest $request): JsonResponse
    {
        $slide = HeroSlide::query()->create($request->validated());
        PublicHeroSlideController::forgetCache();

        return response()->json($slide, 201);
    }

    public function update(SaveHeroSlideRequest $request, HeroSlide $heroSlide): JsonResponse
    {
        $this->assertGlobal($heroSlide);
        $heroSlide->update($request->validated());
        PublicHeroSlideController::forgetCache();

        return response()->json($heroSlide);
    }

    public function updateStatus(UpdateHeroSlideStatusRequest $request, HeroSlide $heroSlide): JsonResponse
    {
        $this->assertGlobal($heroSlide);
        $heroSlide->update(['is_active' => $request->validated('is_active')]);
        PublicHeroSlideController::forgetCache();

        return response()->json($heroSlide);
    }

    public function destroy(HeroSlide $heroSlide): JsonResponse
    {
        $this->assertGlobal($heroSlide);
        $heroSlide->delete();
        PublicHeroSlideController::forgetCache();

        return response()->json(null, 204);
    }

    private function assertGlobal(HeroSlide $slide): void
    {
        abort_unless($slide->affiliate_id === null, 404);
    }
}
