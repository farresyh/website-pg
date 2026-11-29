<?php

namespace App\Http\Controllers;

use App\Models\MessageSubscription;
use App\Support\BrandIdentity;
use Illuminate\Contracts\View\View;

/**
 * ADR-141 decision 26: the email's one-click unsubscribe (a signed URL, so
 * nobody can unsubscribe someone else by guessing an id). Idempotent.
 */
class NightMarketUnsubscribeController extends Controller
{
    public function __invoke(MessageSubscription $alert): View
    {
        // The route parameter keeps its name: links already in inboxes carry this id (ADR-068 2026-11-29 addendum, decision 11).
        abort_unless($alert->purpose === MessageSubscription::PURPOSE_NIGHT_MARKET && $alert->channel === MessageSubscription::CHANNEL_EMAIL, 404);

        if ($alert->opted_out_at === null) {
            $alert->update(['opted_out_at' => now()]);
        }

        return view('night-market.unsubscribed', ['storeName' => BrandIdentity::of($alert->affiliate_id)->name]);
    }
}
