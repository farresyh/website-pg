<?php

namespace App\Http\Requests\Tracking;

/**
 * ADR-151 decision 12: the optional `tracking` object the checkout browser
 * sends with Confirm Pay (and the membership subscribe request): vendor
 * cookie IDs it read from its own first-party cookies, which never reach
 * the API as cookies (the call is cross-site), and the page path. Charset
 * and length gated; never part of the idempotency hash or any money field.
 *
 * A bad value is dropped before validation (`sanitize()`), never answered
 * with a 422: analytics must never fail a checkout.
 */
final class TrackingContextRules
{
    private const TOKEN = ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._\-]+$/'];

    /** @var array<string, string> each key's pattern, length cap included */
    private const PATTERNS = [
        'ga_client_id' => '/^[0-9]+\.[0-9]+$/',
        'ga_session_id' => '/^[0-9]{1,32}$/',
        'fbp' => '/^[A-Za-z0-9._\-]{1,255}$/',
        'fbc' => '/^[A-Za-z0-9._\-]{1,255}$/',
        'ttp' => '/^[A-Za-z0-9._\-]{1,255}$/',
        'ttclid' => '/^[A-Za-z0-9._\-]{1,255}$/',
        'page_path' => '/^\/[^\s?#]{0,511}$/',
    ];

    /**
     * The request's `tracking` with every unknown key and bad value removed
     * (null when nothing is left). Called from `prepareForValidation()`.
     *
     * @return array<string, string>|null
     */
    public static function sanitize(mixed $tracking): ?array
    {
        if (! is_array($tracking)) {
            return null;
        }
        $clean = [];
        foreach (self::PATTERNS as $key => $pattern) {
            $value = $tracking[$key] ?? null;
            if (is_string($value) && mb_strlen($value) <= ($key === 'ga_client_id' ? 64 : 512) && preg_match($pattern, $value) === 1) {
                $clean[$key] = $value;
            }
        }

        return $clean === [] ? null : $clean;
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'tracking' => ['nullable', 'array'],
            'tracking.ga_client_id' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]+\.[0-9]+$/'],
            'tracking.ga_session_id' => ['nullable', 'string', 'max:32', 'regex:/^[0-9]+$/'],
            'tracking.fbp' => self::TOKEN,
            'tracking.fbc' => self::TOKEN,
            'tracking.ttp' => self::TOKEN,
            'tracking.ttclid' => self::TOKEN,
            'tracking.page_path' => ['nullable', 'string', 'max:512', 'regex:/^\/[^\s?#]*$/'],
        ];
    }
}
