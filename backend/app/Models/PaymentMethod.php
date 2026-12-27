<?php

namespace App\Models;

use App\Services\Payment\PaymentCategory;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Payment\PaymentSurface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * SET-7/SET-11: an admin-curated, per-channel record of which CHIP
 * payment channels are actually usable and what they cost — see the
 * create_payment_methods_table migration's doc comment for why this is
 * curated rather than synced. CHIP does expose
 * `GET /payment_methods/?brand_id=…&currency=MYR` (ADR-022's 2026-09-01
 * addendum), but auto-syncing from it is deliberately not built —
 * activation stays a manual admin action gated on a real smoke test
 * (ADR-022 decision 5).
 */
class PaymentMethod extends Model
{
    protected $fillable = [
        'channel_code',
        'method_key',
        'label',
        'category',
        'gateway',
        'currency',
        'is_active',
        'percentage_rate',
        'flat_fee_minor',
        'min_order_minor',
        'min_fee_minor',
        'max_order_minor',
        'fee_bands',
        'requires_issuer',
        'last_tested_at',
        'last_test_result',
        'failed_checks',
        'down_since',
        'offered_storefront',
        'offered_membership',
        'offered_reseller_topup',
        'payable_minutes',
        'qr_lifetime_seconds',
    ];

    /** ADR-022 2026-12-11 PayLater addendum, decision 10: every reader gets the category's name from one place. */
    protected $appends = ['category_label'];

    protected $casts = [
        'is_active' => 'boolean',
        'percentage_rate' => 'decimal:2',
        'flat_fee_minor' => 'integer',
        'min_order_minor' => 'integer',
        'min_fee_minor' => 'integer',
        'max_order_minor' => 'integer',
        'fee_bands' => 'array',
        'requires_issuer' => 'boolean',
        'last_tested_at' => 'datetime',
        'failed_checks' => 'integer',
        'down_since' => 'datetime',
        'offered_storefront' => 'boolean',
        'offered_membership' => 'boolean',
        'offered_reseller_topup' => 'boolean',
        'payable_minutes' => 'integer',
        'qr_lifetime_seconds' => 'integer',
    ];

    /**
     * ADR-076 2026-11-12 addendum, decision 2: the methods a payer is
     * offered, in the order they are shown. The portal catalog and the
     * bot's `.topupbaki` both read this, so the group and the portal never
     * offer from different sets. ADR-022 2026-12-04 addendum, decision 14:
     * always for one surface.
     */
    public function scopeOffered(Builder $query, PaymentSurface $surface, string $currency): Builder
    {
        // Groups in PaymentCategory's display order (ADR-022 2026-12-11 PayLater addendum, decision 10).
        // ADR-154 2026-12-14 addendum, decision 4: one currency's methods. Reseller top-ups stay MYR;
        // a membership pays in its region's currency (PR 5 addendum, point 11).
        return $query->usable()->where($surface->column(), true)->where('currency', $currency)->showableOn($surface)
            ->orderByRaw(PaymentCategory::orderSql())->orderBy('label');
    }

    /**
     * PRD §16 item 180: the one lookup by channel code, active or not.
     * For a payment already started (a pending attempt's gateway, a
     * receipt's label): switching a method off must not strand it.
     */
    public function scopeForChannel(Builder $query, string $channelCode): Builder
    {
        return $query->where('channel_code', $channelCode);
    }

    /**
     * The labels of several channels at once, active or not (a listed
     * payment's method, ADR-131 2026-11-26 addendum): one query for a page.
     *
     * @param  list<string>  $channelCodes
     * @return array<string, string> channel code => label
     */
    public static function labelsForChannels(array $channelCodes): array
    {
        return $channelCodes === [] ? [] : static::query()->whereIn('channel_code', array_values(array_unique($channelCodes)))->pluck('label', 'channel_code')->all();
    }

    /**
     * Every method row's label and category, keyed by channel code: one
     * query for a page of orders or a report (2026-12-11, ADR-022 GrabPay
     * addendum), read through paidThroughLabel().
     *
     * @return array<string, array{label: string, category: string}>
     */
    public static function channelIndex(): array
    {
        $rows = static::query()->get(['channel_code', 'label', 'category', 'method_key', 'gateway']);
        // ADR-022 2026-12-11 Curlec addendum, decision 4: where one method has rows on two gateways,
        // admin labels name the gateway ("Touch 'n Go eWallet · Curlec"). Admin readers only: the
        // affiliate report gets the category, never this label (ADR-001).
        $gatewaysPerMethod = $rows->whereNotNull('method_key')->groupBy('method_key')->map(fn ($g) => $g->pluck('gateway')->unique()->count());
        $gateways = app(PaymentGatewayFactory::class);

        return $rows->mapWithKeys(fn (self $m) => [$m->channel_code => [
            'label' => ($gatewaysPerMethod[$m->method_key] ?? 1) > 1 ? $m->label.' · '.$gateways->displayName($m->gateway) : $m->label,
            'category' => $m->category,
        ]])->all();
    }

    /**
     * The label of the method that took an order's payment (which e-wallet,
     * not just "e-wallet"), or null to fall back to the stored category:
     * only when the order's category is its channel's own. A full voucher
     * cover keeps the channel picked at checkout, a reseller-wallet order
     * has none, an old order may have none.
     *
     * @param  array<string, array{label: string, category: string}>  $index  from channelIndex()
     */
    public static function paidThroughLabel(array $index, ?string $channelCode, ?string $paymentMethod): ?string
    {
        $row = $channelCode === null ? null : ($index[$channelCode] ?? null);

        return $row !== null && $row['category'] === $paymentMethod ? $row['label'] : null;
    }

    public function getCategoryLabelAttribute(): string
    {
        return PaymentCategory::labelFor($this->category);
    }

    /**
     * The name of an order's stored `payment_method` when no method row names
     * it: the category's name, a reseller-wallet order's "Wallet", a full
     * voucher cover's "Voucher (full cover)". Admin and partner readers use it,
     * so no frontend keeps its own map (ADR-022 2026-12-11 PayLater addendum, decision 10).
     */
    public static function orderMethodLabel(?string $paymentMethod): string
    {
        return match ($paymentMethod) {
            null, '', 'unknown' => '—',
            'voucher' => 'Voucher (full cover)',
            default => PaymentCategory::labelFor($paymentMethod),
        };
    }

    /**
     * What a customer is told paid for an order (the track page, the WhatsApp
     * status card, the email receipt): the method's own label, never the
     * admin's gateway suffix; the category's name when the order's category
     * is not its channel's own (a full voucher cover, an old order).
     */
    public static function customerLabel(?string $channelCode, ?string $paymentMethod): ?string
    {
        if ($paymentMethod === null || $paymentMethod === '') {
            return null;
        }
        $row = $channelCode === null ? null : static::query()->forChannel($channelCode)->first(['label', 'category']);

        return $row !== null && $row->category === $paymentMethod ? $row->label : PaymentCategory::labelFor($paymentMethod);
    }

    /** The same lookup for a new charge: only a method active and offered on that surface may take one. */
    public function scopeChargeableForChannel(Builder $query, string $channelCode, PaymentSurface $surface, string $currency): Builder
    {
        // ADR-154 2026-12-14 addendum, decision 4: a method is chargeable only in its own currency.
        return $query->forChannel($channelCode)->usable()->where($surface->column(), true)->where('currency', $currency)->showableOn($surface);
    }

    /**
     * Switched on by the founder and not found down by the system
     * (PaymentMethodHealth, ADR-154 2026-12-27 addendum).
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->where('is_active', true)->whereNull('down_since');
    }

    /**
     * ADR-022 2026-12-14 second addendum, decision 9: a method shown as our
     * own QR is offered only where a QR can be shown. Read here, so no
     * surface switch or raw insert can offer it elsewhere.
     */
    public function scopeShowableOn(Builder $query, PaymentSurface $surface): Builder
    {
        return $surface->showsQr() ? $query : $query->whereNull('qr_lifetime_seconds');
    }

    /**
     * ADR-022 2026-12-14 second addendum, decision 2: when a payment started
     * now on this channel must be paid by. The row is found even when switched
     * off (a resume after the switch), else the config's window.
     */
    public static function payableUntil(string $channelCode): CarbonImmutable
    {
        $minutes = static::query()->forChannel($channelCode)->value('payable_minutes')
            ?? (int) config('services.payment.payable_minutes');

        return CarbonImmutable::now()->addMinutes((int) $minutes);
    }
}
