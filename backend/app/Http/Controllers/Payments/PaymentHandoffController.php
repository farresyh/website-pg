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
 * - A `seamless` hand-off (ADR-022 2026-12-19 Fiuu addendum, decision 5) is
 *   a page whose one script posts the stored fields to the gateway, checks
 *   that the answer names an address under an allowed host and path, and
 *   follows it: a form `POST` of the answer's fields when the hand-off's
 *   method is POST (Touch 'n Go on a phone), else a redirect with them as
 *   the query (GrabPay), as Fiuu's own plugin does. The fields sit in a data block that never executes; the CSP allows
 *   that one script by its hash and that one host for the request.
 *
 * Both answer for as long as the row exists, so a reload or the back button
 * works until the payment is final, except that a hand-off past its
 * payment's window sends the customer to the status page instead.
 */
class PaymentHandoffController extends Controller
{
    /** The page's only script; the CSP allows exactly this text by its hash. */
    public const SUBMIT_SCRIPT = "document.getElementById('handoff').submit();";

    /** A `seamless` page's only script (decision 5): post, check the host, follow; else show the fallback. */
    public const SEAMLESS_SCRIPT = <<<'JS'
(function(){var c=JSON.parse(document.getElementById('handoff-data').textContent);var fail=function(){document.getElementById('opening').hidden=true;document.getElementById('failed').hidden=false;};var allowed=function(u){var at=u.hostname+u.pathname;return u.protocol==='https:'&&!u.username&&!u.port&&c.allow.some(function(p){return at.indexOf(p)===0;});};fetch(c.target,{method:'POST',body:new URLSearchParams(c.post),credentials:'omit',referrerPolicy:'no-referrer'}).then(function(r){return r.json();}).then(function(j){var u=j&&j.status===true&&typeof j.gateURL==='string'?new URL(j.gateURL):null;if(!u||!allowed(u)){fail();return;}var r=j.redirect&&typeof j.redirect==='object'?j.redirect:null;if(r&&c.method==='POST'){var f=document.createElement('form');f.method='POST';f.action=u.href;Object.keys(r).forEach(function(k){var i=document.createElement('input');i.type='hidden';i.name=k;i.value=String(r[k]);f.appendChild(i);});document.body.appendChild(f);f.submit();return;}if(r){Object.keys(r).forEach(function(k){u.searchParams.set(k,String(r[k]));});}location.replace(u.href);}).catch(fail);})();
JS;

    public function go(string $token): Response|RedirectResponse
    {
        $handoff = PaymentHandoff::query()->where('token', $token)->first();

        if ($handoff === null) {
            return $this->noStore(redirect()->away(BrandIdentity::of(null)->origin));
        }

        if ($handoff->hasExpired()) {
            return $this->noStore(redirect()->away($handoff->return_url ?: BrandIdentity::of(null)->origin));
        }

        if ($handoff->kind === PaymentHandoff::KIND_URL) {
            return $this->noStore(redirect()->away($handoff->target));
        }

        if ($handoff->kind === PaymentHandoff::KIND_SEAMLESS) {
            return $this->seamless($handoff);
        }

        if ($handoff->kind !== PaymentHandoff::KIND_FORM) {
            // A QR is drawn on the status page, never here.
            return $this->noStore(redirect()->away($handoff->return_url ?: BrandIdentity::of(null)->origin));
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

    private function seamless(PaymentHandoff $handoff): Response
    {
        $origin = parse_url($handoff->target, PHP_URL_SCHEME).'://'.parse_url($handoff->target, PHP_URL_HOST);
        $hash = base64_encode(hash('sha256', self::SEAMLESS_SCRIPT, true));
        $data = json_encode([
            'target' => $handoff->target,
            'post' => $handoff->fields['post'] ?? [],
            'allow' => array_values($handoff->fields['allow'] ?? []),
            'method' => $handoff->fields['method'] ?? 'GET',
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        // A form may only go where the script may send the customer.
        $formAction = collect($handoff->fields['allow'] ?? [])->map(fn (string $prefix) => 'https://'.strtok($prefix, '/'))->unique()->implode(' ');

        return $this->noStore(response()->view('payment-handoff-seamless', [
            'data' => $data,
            'script' => self::SEAMLESS_SCRIPT,
            'back' => $handoff->return_url ?: BrandIdentity::of(null)->origin,
        ]))->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; script-src 'sha256-{$hash}'; connect-src {$origin}; form-action {$formAction}; base-uri 'none'; frame-ancestors 'none'");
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
