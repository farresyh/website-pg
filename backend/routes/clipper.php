<?php

use App\Http\Controllers\Clipper\ClipController;
use App\Http\Controllers\Clipper\ClipperAccountsController;
use App\Http\Controllers\Clipper\ClipperAuthController;
use App\Http\Controllers\Clipper\ClipperHomeController;
use App\Http\Controllers\Clipper\ClipperPayoutController;
use App\Services\Clip\ClipTermsService;
use Illuminate\Support\Facades\Route;

/*
| ADR-148 (PekanClip): every clipper endpoint, under /api/clipper (included from routes/api.php,
| which is already over 1,300 lines). Authenticated routes sit behind `auth:affiliate` +
| `account.type:clipper`; ClipperAccountTest checks each one declares it.
*/

// Public: whether sign-ups are open, and the Terms version a sign-up accepts.
Route::get('/status', [ClipperAuthController::class, 'status'])->middleware('throttle:60,1,clipper-status');
// G1: the landing page's open campaigns (no sign-in; clip terms only, T19).
Route::get('/open-campaigns', [ClipperHomeController::class, 'openCampaigns'])->middleware('throttle:60,1,clipper-open-campaigns');
// P1–P3: the public campaign pages. The site reads them on its server, cached for a minute.
Route::get('/browse-campaigns', [ClipperHomeController::class, 'browseCampaigns'])->middleware('throttle:120,1,clipper-browse');
Route::get('/browse-campaigns/{campaign}', [ClipperHomeController::class, 'browseCampaign'])->whereNumber('campaign')->middleware('throttle:120,1,clipper-browse');
Route::post('/register', [ClipperAuthController::class, 'register'])->middleware('throttle:clipper-register');
Route::post('/login', [ClipperAuthController::class, 'login'])->middleware('throttle:5,1,clipper-login');
Route::post('/set-password', [ClipperAuthController::class, 'setPassword'])->middleware('throttle:6,1,clipper-set-password');
// Per IP here; the password broker adds 60 seconds per user.
Route::post('/forgot-password', [ClipperAuthController::class, 'forgotPassword'])->middleware('throttle:5,1,clipper-forgot-password');

// ADR-148 PR 7: Google sign-in (M5–M7) and the OAuth callbacks. A callback is a browser redirect
// from the provider, so it carries no bearer token: it trusts only its single-use state.
Route::post('/oauth/google/start', [ClipperAuthController::class, 'googleStart'])->middleware('throttle:10,1,clipper-google-start');
Route::get('/oauth/google/callback', [ClipperAuthController::class, 'googleCallback'])->middleware('throttle:20,1,clipper-oauth-callback');
Route::post('/oauth/google/exchange', [ClipperAuthController::class, 'googleExchange'])->middleware('throttle:10,1,clipper-google-exchange');
// Y11: one connect callback per platform; TikTok's registered redirect URL (`/oauth/tiktok/callback`) is unchanged.
Route::get('/oauth/{platform}/callback', [ClipperAccountsController::class, 'callback'])->whereIn('platform', ClipTermsService::PLATFORMS)->middleware('throttle:20,1,clipper-oauth-callback');

Route::middleware(['auth:affiliate', 'account.type:clipper'])->group(function () {
    Route::get('/me', [ClipperAuthController::class, 'me']);
    Route::put('/profile', [ClipperAuthController::class, 'updateProfile'])->middleware('throttle:10,1,clipper-profile');
    // ADR-148 PR 8 (G1, G2): Overview and the campaigns.
    Route::get('/overview', [ClipperHomeController::class, 'overview']);
    Route::get('/campaigns', [ClipperHomeController::class, 'campaigns']);
    Route::get('/campaigns/{campaign}', [ClipperHomeController::class, 'campaign'])->whereNumber('campaign');
    Route::post('/logout', [ClipperAuthController::class, 'logout']);
    // ADR-148 PR 4: submit a clip (decision 30, F5) and list your own.
    Route::get('/clips', [ClipController::class, 'index']);
    Route::post('/clips', [ClipController::class, 'store'])->middleware('throttle:10,1,clipper-submit');
    // ADR-148 PR 6 (W3): payouts and the payout bank details; PR 8 builds the pages.
    Route::get('/payouts', [ClipperPayoutController::class, 'show']);
    Route::put('/bank', [ClipperPayoutController::class, 'updateBank'])->middleware('throttle:5,1,clipper-bank');
    // ADR-148 PR 7 (F11), Y11: connected accounts, one connect flow for every platform.
    Route::get('/accounts', [ClipperAccountsController::class, 'index']);
    Route::post('/accounts/{platform}/connect', [ClipperAccountsController::class, 'connect'])->whereIn('platform', ClipTermsService::PLATFORMS)->middleware('throttle:10,1,clipper-connect');
    Route::post('/accounts/{platform}/finish', [ClipperAccountsController::class, 'finish'])->whereIn('platform', ClipTermsService::PLATFORMS)->middleware('throttle:10,1,clipper-connect-finish');
    Route::delete('/accounts/{account}', [ClipperAccountsController::class, 'disconnect'])->whereNumber('account')->middleware('throttle:10,1,clipper-disconnect');
});
