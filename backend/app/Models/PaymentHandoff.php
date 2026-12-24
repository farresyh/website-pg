<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * ADR-022 2026-12-11 Curlec addendum, decision 8: where a customer is sent to
 * pay a gateway payment, kept because the gateway's GET does not return it.
 * One row per `(gateway, payment_ref)`; the first one written wins, so a
 * replay always hands back the same place.
 *
 * - `url`: the customer goes straight to `target` (a wallet's own page).
 * - `form`: our hand-off page posts `fields` to `target`; never the gateway's HTML.
 * - `qr`: `target` is a QR's EMV payload, drawn on our own page (ADR-022 2026-12-14 addendum).
 * - `seamless`: our hand-off page's own script posts `fields` to `target` and follows the
 *   wallet address it answers, if its host is allowed (ADR-022 2026-12-19 Fiuu addendum, decision 5).
 *
 * `expires_at`, when set, is the payment's window: the hand-off page refuses after it.
 *
 * @property Carbon|null $expires_at
 */
class PaymentHandoff extends Model
{
    public const UPDATED_AT = null;

    public const KIND_URL = 'url';

    public const KIND_FORM = 'form';

    public const KIND_QR = 'qr';

    public const KIND_SEAMLESS = 'seamless';

    protected $fillable = ['token', 'gateway', 'payment_ref', 'kind', 'target', 'fields', 'return_url', 'expires_at'];

    protected $hidden = ['fields'];

    protected $casts = [
        'fields' => 'encrypted:array',
        'expires_at' => 'datetime',
    ];

    /**
     * @param  array<string, string>|null  $fields
     * @param  string|null  $token  one made earlier by newToken(), when the gateway was already given its return URL
     * @param  CarbonInterface|null  $expiresAt  the payment's window, after which the page refuses
     */
    public static function remember(string $gateway, string $paymentRef, string $kind, string $target, ?array $fields = null, ?string $returnUrl = null, ?string $token = null, ?CarbonInterface $expiresAt = null): self
    {
        if ($existing = self::for($gateway, $paymentRef)) {
            return $existing;
        }

        try {
            return self::query()->create([
                'token' => $token ?? self::newToken(),
                'gateway' => $gateway,
                'payment_ref' => $paymentRef,
                'kind' => $kind,
                'target' => $target,
                'fields' => $fields,
                'return_url' => $returnUrl,
                'expires_at' => $expiresAt,
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent replay wrote it first: theirs wins.
            return self::for($gateway, $paymentRef);
        }
    }

    /** At least 128 bits (43 base-62 characters ≈ 256): never guessable, never the order number. */
    public static function newToken(): string
    {
        return Str::random(43);
    }

    public static function for(string $gateway, string $paymentRef): ?self
    {
        return self::query()->where('gateway', $gateway)->where('payment_ref', $paymentRef)->first();
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Where the checkout sends the customer: the wallet itself, or our page that posts the form. */
    public function actionUrl(): string
    {
        return $this->kind === self::KIND_URL ? $this->target : route('payments.handoff', ['token' => $this->token]);
    }
}
