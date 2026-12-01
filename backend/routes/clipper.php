<?php

use App\Http\Controllers\Clipper\ClipperAuthController;
use Illuminate\Support\Facades\Route;

/*
| ADR-148 (PekanClip): every clipper endpoint, under /api/clipper (included from routes/api.php,
| which is already over 1,300 lines). Authenticated routes sit behind `auth:affiliate` +
| `account.type:clipper`; ClipperAccountTest checks each one declares it.
*/

Route::post('/register', [ClipperAuthController::class, 'register'])->middleware('throttle:clipper-register');
Route::post('/login', [ClipperAuthController::class, 'login'])->middleware('throttle:5,1,clipper-login');
Route::post('/set-password', [ClipperAuthController::class, 'setPassword'])->middleware('throttle:6,1,clipper-set-password');
// Per IP here; the password broker adds 60 seconds per user.
Route::post('/forgot-password', [ClipperAuthController::class, 'forgotPassword'])->middleware('throttle:5,1,clipper-forgot-password');

Route::middleware(['auth:affiliate', 'account.type:clipper'])->group(function () {
    Route::get('/me', [ClipperAuthController::class, 'me']);
    Route::post('/logout', [ClipperAuthController::class, 'logout']);
});
