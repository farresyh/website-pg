<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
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
 */
class PaymentHandoff extends Model
{
    public const UPDATED_AT = null;

    public const KIND_URL = 'url';

    public const KIND_FORM = 'form';

    public const KIND_QR = 'qr';

    protected $fillable = ['token', 'gateway', 'payment_ref', 'kind', 'target', 'fields', 'return_url'];

    protected $hidden = ['fields'];

    protected $casts = [
        'fields' => 'encrypted:array',
    ];

    /**
     * @param  array<string, string>|null  $fields
     * @param  string|null  $token  one made earlier by newToken(), when the gateway was already given its return URL
     */
    public static function remember(string $gateway, string $paymentRef, string $kind, string $target, ?array $fields = null, ?string $returnUrl = null, ?string $token = null): self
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

    /** Where the checkout sends the customer: the wallet itself, or our page that posts the form. */
    public function actionUrl(): string
    {
        return $this->kind === self::KIND_URL ? $this->target : route('payments.handoff', ['token' => $this->token]);
    }
}
