<?php

use App\Http\Controllers\Clipper\ClipController;
use App\Http\Controllers\Clipper\ClipperAuthController;
use App\Http\Controllers\Clipper\ClipperPayoutController;
use Illuminate\Support\Facades\Route;

/*
| ADR-148 (PekanClip): every clipper endpoint, under /api/clipper (included from routes/api.php,
| which is already over 1,300 lines). Authenticated routes sit behind `auth:affiliate` +
| `account.type:clipper`; ClipperAccountTest checks each one declares it.
*/

// Public: whether sign-ups are open, and the Terms version a sign-up accepts.
Route::get('/status', [ClipperAuthController::class, 'status'])->middleware('throttle:60,1,clipper-status');
Route::post('/register', [ClipperAuthController::class, 'register'])->middleware('throttle:clipper-register');
Route::post('/login', [ClipperAuthController::class, 'login'])->middleware('throttle:5,1,clipper-login');
Route::post('/set-password', [ClipperAuthController::class, 'setPassword'])->middleware('throttle:6,1,clipper-set-password');
// Per IP here; the password broker adds 60 seconds per user.
Route::post('/forgot-password', [ClipperAuthController::class, 'forgotPassword'])->middleware('throttle:5,1,clipper-forgot-password');

Route::middleware(['auth:affiliate', 'account.type:clipper'])->group(function () {
    Route::get('/me', [ClipperAuthController::class, 'me']);
    Route::post('/logout', [ClipperAuthController::class, 'logout']);
    // ADR-148 PR 4: submit a clip (decision 30, F5) and list your own.
    Route::get('/clips', [ClipController::class, 'index']);
    Route::post('/clips', [ClipController::class, 'store'])->middleware('throttle:10,1,clipper-submit');
    // ADR-148 PR 6 (W3): payouts and the payout bank details; PR 8 builds the pages.
    Route::get('/payouts', [ClipperPayoutController::class, 'show']);
    Route::put('/bank', [ClipperPayoutController::class, 'updateBank'])->middleware('throttle:5,1,clipper-bank');
});
