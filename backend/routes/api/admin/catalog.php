<?php

use App\Http\Controllers\Admin\CrawlerRuleController;
use App\Http\Controllers\Admin\FaqController;
use App\Http\Controllers\Admin\GalleryImageController;
use App\Http\Controllers\Admin\GameContentController;
use App\Http\Controllers\Admin\GameSeoController;
use App\Http\Controllers\Admin\HeroSlideController as AdminHeroSlideController;
use App\Http\Controllers\Admin\RedirectController;
use App\Http\Controllers\Admin\SeoController as AdminSeoController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\PackageController;
use App\Services\Region\Region;
use Illuminate\Support\Facades\Route;

/*
| Games and packages, images, hero slides and SEO. Included from routes/api.php inside its admin group (`auth:sanctum` + `admin.session`).
*/

// GAME-1..5/6/7 — Admin Games & Packages management.
Route::middleware('admin.role:super_admin,admin')->group(function () {
    Route::get('/games', [GameController::class, 'index']);
    Route::post('/games', [GameController::class, 'store']);
    Route::post('/games/reorder', [GameController::class, 'reorder']);
    Route::put('/games/{game}/credential-schema', [GameController::class, 'updateCredentialSchema']);
    Route::get('/games/{game}', [GameController::class, 'show']);
    Route::put('/games/{game}', [GameController::class, 'update']);
    Route::delete('/games/{game}', [GameController::class, 'destroy']);
    Route::get('/games/{game}/packages', [GameController::class, 'packages']);
    Route::get('/packages/{package}/price-history', [PackageController::class, 'priceHistory']);

    // ADR-126 F1: joki keeps its own packages.
    Route::middleware('not.joki')->group(function () {
        Route::post('/games/{game}/packages/combo', [PackageController::class, 'storeCombo']);
        Route::post('/games/{game}/packages/manual', [PackageController::class, 'storeManual']);

        Route::put('/packages/{package}', [PackageController::class, 'update']);
        Route::patch('/packages/{package}/markup', [PackageController::class, 'updateMarkup']);
        Route::patch('/packages/{package}/cost', [PackageController::class, 'updateCost']);
        Route::patch('/packages/{package}/status', [PackageController::class, 'updateStatus']);
        Route::patch('/packages/{package}/denomination', [PackageController::class, 'updateDenomination']);
        Route::patch('/packages/{package}/catalog-code', [PackageController::class, 'updateCatalogCode']);
        Route::patch('/packages/{package}/combo-override', [PackageController::class, 'updateComboOverride']);
        Route::delete('/packages/{package}', [PackageController::class, 'destroy']);
    });
});

// IMG-1/IMG-2 — Image Gallery: upload/browse/search/delete, feeds
// Game.image_url / HeroSlide.image_url via copy-URL (see
// GalleryImageController's doc comment).
Route::middleware('admin.role:super_admin,admin')->prefix('gallery/images')->group(function () {
    Route::get('/', [GalleryImageController::class, 'index']);
    Route::post('/', [GalleryImageController::class, 'store']);
    Route::get('/{gallery_image}/references', [GalleryImageController::class, 'references']);
    Route::delete('/{gallery_image}', [GalleryImageController::class, 'destroy']);
});

// Hero Banner admin CRUD (docs/prd.md §14/§15 backlog).
Route::middleware('admin.role:super_admin,admin')->prefix('hero-slides')->group(function () {
    Route::get('/', [AdminHeroSlideController::class, 'index']);
    Route::post('/', [AdminHeroSlideController::class, 'store']);
    Route::put('/{hero_slide}', [AdminHeroSlideController::class, 'update']);
    Route::patch('/{hero_slide}/status', [AdminHeroSlideController::class, 'updateStatus']);
    Route::delete('/{hero_slide}', [AdminHeroSlideController::class, 'destroy']);
});

// ADR-029 — SEO Management: Overview, Global Settings/Meta
// Templates (one table, decision 2), Game SEO (decision 11),
// Redirects (decision 3/9), Scripts (addendum 2 decision 13),
// Crawler (addendum 2 decision 14). Same tier as Settings —
// decision 6, no affiliate self-service portal yet.
Route::middleware('admin.role:super_admin')->prefix('seo')->group(function () {
    Route::get('/overview', [AdminSeoController::class, 'overview']);
    Route::get('/settings', [AdminSeoController::class, 'settings']);
    Route::put('/settings', [AdminSeoController::class, 'updateSettings']);
    // ADR-154 PR 7b-3 addendum: each foreign region's SEO text.
    Route::get('/regions', [AdminSeoController::class, 'regions']);
    Route::put('/regions/{region}', [AdminSeoController::class, 'updateRegion']);

    Route::get('/games', [GameSeoController::class, 'index']);
    Route::get('/games/{game}', [GameSeoController::class, 'show']);
    Route::put('/games/{game}', [GameSeoController::class, 'update']);
    // ADR-140 decision 6 and its 2026-12-17 addendum: one locale's content.
    Route::put('/games/{game}/content/{locale}', [GameContentController::class, 'update'])
        ->whereIn('locale', Region::locales());

    Route::get('/redirects', [RedirectController::class, 'index']);
    Route::post('/redirects', [RedirectController::class, 'store']);
    Route::put('/redirects/{redirect}', [RedirectController::class, 'update']);
    Route::delete('/redirects/{redirect}', [RedirectController::class, 'destroy']);
    // ADR-120 decision 13: platform-wide FAQ.
    Route::get('/faqs', [FaqController::class, 'index']);
    Route::post('/faqs', [FaqController::class, 'store']);
    Route::put('/faqs/{faq}', [FaqController::class, 'update']);
    Route::delete('/faqs/{faq}', [FaqController::class, 'destroy']);

    // ADR-101 decision 9: reverses ADR-029 addendum 2 decision 13 —
    // admin-authored free-text <script> injection (`/scripts` CRUD,
    // SeoScriptController) removed. It defeated any CSP allowlist by
    // design; GA/fb_pixel_id/tiktok_pixel_id (AffiliateSeoSettings,
    // above) already cover the only three vendors this was ever
    // actually used for. The dead `seo_scripts` table and model were
    // dropped by ADR-151 decision 18.

    Route::get('/crawler-rules', [CrawlerRuleController::class, 'index']);
    Route::post('/crawler-rules', [CrawlerRuleController::class, 'store']);
    Route::put('/crawler-rules/{crawler_rule}', [CrawlerRuleController::class, 'update']);
    Route::delete('/crawler-rules/{crawler_rule}', [CrawlerRuleController::class, 'destroy']);
});
