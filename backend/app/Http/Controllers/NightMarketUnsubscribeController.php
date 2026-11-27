<?php

namespace App\Http\Controllers;

use App\Models\NightMarketAlert;
use App\Support\BrandIdentity;
use Illuminate\Contracts\View\View;

/**
 * ADR-141 decision 26: the email's one-click unsubscribe (a signed URL, so
 * nobody can unsubscribe someone else by guessing an id). Idempotent.
 */
class NightMarketUnsubscribeController extends Controller
{
    public function __invoke(NightMarketAlert $alert): View
    {
        if ($alert->opted_out_at === null) {
            $alert->update(['opted_out_at' => now()]);
        }

        return view('night-market.unsubscribed', ['storeName' => BrandIdentity::of($alert->affiliate_id)->name]);
    }
}
