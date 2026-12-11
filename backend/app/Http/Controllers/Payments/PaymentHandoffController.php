<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\PaymentHandoff;
use App\Support\BrandIdentity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * ADR-022 2026-12-11 Curlec addendum, decisions 8 and 9.
 *
 * - go(): the customer arrives from checkout and is sent on to pay. A `url`
 *   hand-off is a redirect; a `form` hand-off is a page of our own markup
 *   that posts the stored fields to the gateway's host. The gateway's own
 *   HTML and scripts are never served: this origin carries the admin
 *   session cookie (ADR-121).
 * - back(): the gateway returns the customer here (Curlec sends a POST). The
 *   body is never read; the customer goes to the return URL stored with the
 *   token. Status comes only from the webhook and the poll.
 *
 * Both answer for as long as the row exists, so a reload or the back button
 * works until the payment is final.
 */
class PaymentHandoffController extends Controller
{
    /** The page's only script; the CSP allows exactly this text by its hash. */
    public const SUBMIT_SCRIPT = "document.getElementById('handoff').submit();";

    public function go(string $token): Response|RedirectResponse
    {
        $handoff = PaymentHandoff::query()->where('token', $token)->first();

        if ($handoff === null) {
            return $this->noStore(redirect()->away(BrandIdentity::of(null)->origin));
        }

        if ($handoff->kind === PaymentHandoff::KIND_URL) {
            return $this->noStore(redirect()->away($handoff->target));
        }

        $host = parse_url($handoff->target, PHP_URL_SCHEME).'://'.parse_url($handoff->target, PHP_URL_HOST);
        $hash = base64_encode(hash('sha256', self::SUBMIT_SCRIPT, true));

        return $this->noStore(response()->view('payment-handoff', [
            'action' => $handoff->target,
            'fields' => $handoff->fields ?? [],
            'script' => self::SUBMIT_SCRIPT,
        ]))->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; script-src 'sha256-{$hash}'; form-action {$host}; base-uri 'none'; frame-ancestors 'none'");
    }

    public function back(string $token): RedirectResponse
    {
        $target = PaymentHandoff::query()->where('token', $token)->value('return_url');

        return $this->noStore(redirect()->away($target ?: BrandIdentity::of(null)->origin, 303));
    }

    /**
     * @template T of Response|RedirectResponse
     *
     * @param  T  $response
     * @return T
     */
    private function noStore(Response|RedirectResponse $response): Response|RedirectResponse
    {
        return $response
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
