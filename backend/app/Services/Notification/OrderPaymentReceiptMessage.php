<?php

namespace App\Services\Notification;

use App\Models\Order;
use App\Models\OrderPaymentReceipt;
use App\Models\PaymentMethod;
use App\Models\PlatformSettings;
use App\Services\Membership\BuyerPromo;
use App\Services\Payment\Charge;
use App\Services\Region\RegionPrice;
use App\Support\BrandIdentity;
use App\Support\MalaysiaTime;
use App\Support\Money;

/**
 * ADR-116 2026-12-06 addendum, decisions 6–10 (and the second addendum, G):
 * what the order payment receipt says, built at send time from columns
 * that never change after Paid (`OrderFactory` writes them once).
 */
final class OrderPaymentReceiptMessage
{
    /**
     * The money lines, each a label and a signed amount in the order's own
     * currency's minor units (null for a label-only line; ADR-154 2026-12-14
     * 4c addendum: `Order::chargeMoney()`). Price is selling + promo, so the
     * lines always sum to the amount paid (the receipt's sum test). A
     * receipt paid after the order failed shows none: the voucher and promo
     * it named were given back (decision 4).
     *
     * @return list<array{0: string, 1: int|null}>
     */
    public static function amountLines(Order $order, bool $afterFailure): array
    {
        if ($afterFailure) {
            return [];
        }

        $money = $order->chargeMoney();
        $lines = [['Price', $money['selling']->minor + $money['promo']->minor]];

        // Decision 8: a label only, so the lines still sum to the total. The
        // saving is normal − selling (ADR-027 2026-12-07 addendum, decision 5):
        // `member_discount_percent` is the tier's cut of the markup, not a price saving.
        $saving = (float) $order->member_discount_percent > 0 ? self::memberSaving($order) : null;
        if ($saving !== null && $saving->minor > 0) {
            $lines[] = ['Member price (you saved '.Money::format($saving).')', null];
        } elseif ($order->night_market_card_id !== null) {
            $lines[] = ['Night Market card', null];
        }

        foreach ([['Promo', -$money['promo']->minor], ['Voucher', -$money['voucher']->minor], ['Transaction fee', $money['fee']->minor]] as $line) {
            if ($line[1] !== 0) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * @param  array{storeName: string, logoUrl: ?string, storeUrl: string, links: bool}  $branding  from `TransactionalMailer::brandingFor()`
     * @return array{subject: string, data: array<string, mixed>}
     */
    public static function build(OrderPaymentReceipt $receipt, array $branding): array
    {
        $order = $receipt->order->loadMissing(['game:id,name', 'package:id,name', 'jokiOrder', 'affiliate:id,is_owned']);
        $brandName = $branding['storeName'];
        $paid = $order->expectedCharge();
        $total = Money::format($paid);
        $line = fn (int $minor) => Money::format(new Charge($paid->currency, $minor));
        $settings = PlatformSettings::current();
        // ADR-116 2026-12-12 and 2026-12-13 addenda: a brand not on our sending domain gets no link.
        $links = $branding['links'];

        return [
            'subject' => "{$brandName} — Payment receipt {$order->order_number} ({$total})",
            'data' => [
                ...$branding,
                // The inbox preview line (fourth addendum).
                'preheader' => $order->isCoveredByVoucher()
                    ? "Order {$order->order_number} is covered by your voucher. Thanks for your order."
                    : "{$total} paid for order {$order->order_number}. Thanks for your order.",
                'orderNumber' => $order->order_number,
                'paidAt' => ($order->paid_at ?? now())->timezone(MalaysiaTime::TIMEZONE)->format('j M Y, g:i A').' (MYT)',
                'product' => self::markdown(self::product($order)),
                'player' => self::markdown(($order->isLoginOrder() ? 'Login ' : 'Player ID ').$order->publicPlayerLabel()),
                'lines' => array_map(fn (array $l) => [$l[0], $l[1] === null ? '' : $line($l[1])], self::amountLines($order, $receipt->after_failure)),
                'total' => $total,
                'opening' => $order->isCoveredByVoucher()
                    ? 'Your voucher covered this order in full.'
                    : "We've received your payment of **{$total}**.",
                'reviewNote' => $receipt->after_failure
                    ? 'Your payment arrived after this order had already closed, so our team is reviewing it. The status page shows the latest, and we will contact you on WhatsApp.'
                    : null,
                'method' => $order->isCoveredByVoucher()
                    ? 'Voucher'
                    : (PaymentMethod::customerLabel($order->channel_code, $order->payment_method) ?? 'Online payment'),
                'trackUrl' => $links ? BrandIdentity::orderStatusUrlAt($branding['storeUrl'], $order->order_number) : null,
                'supportUrl' => $links ? self::supportUrl($order, $brandName) : null,
                // Without a link, the same CS number as plain text.
                'supportPhone' => $links ? null : (trim((string) config('services.openwa.cs_phone')) ?: null),
                // ADR-055 2026-12-08 addendum: one promo line (lawyer-cleared 2026-12-08).
                'promoLine' => $links ? app(BuyerPromo::class)->receiptLine($order, $branding['storeUrl']) : null,
                // Decision 8 (Q25): the full seller block on an owned brand; a
                // third-party affiliate's receipt names only the collector.
                'seller' => $order->affiliate?->is_owned && $settings->company_legal_name !== null ? $settings->sellerBlock() : null,
                'collectorLine' => $order->affiliate?->is_owned || $settings->company_legal_name === null
                    ? null
                    : "Payment collected by {$settings->company_legal_name}",
            ],
        ];
    }

    /** Decision 8: the snapshot name; a joki order names its ranks, a combo its sold name. */
    private static function product(Order $order): string
    {
        $joki = $order->jokiOrder;

        if ($joki !== null) {
            return 'Joki MLBB: '.($joki->from_rank['label'] ?? '?').' → '.($joki->to_rank['label'] ?? '?');
        }

        return ($order->publicProductName() ?? 'Top up').($order->game?->name ? ' · '.$order->game->name : '');
    }

    /** Decision 8 (Q26): the CS number, the same prefill the order page's support button sends. */
    private static function supportUrl(Order $order, string $brandName): ?string
    {
        $digits = preg_replace('/\D/', '', (string) config('services.openwa.cs_phone'));

        if ($digits === '') {
            return null;
        }

        $text = "Salam support {$brandName}, saya perlukan bantuan untuk order {$order->order_number} (".($order->game?->name ?? 'Top Up').').';

        return "https://wa.me/{$digits}?text=".rawurlencode($text);
    }

    /** The player label is typed by the customer: Markdown in it must stay text, never a link or a table break. */
    private static function markdown(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_\[\]()#|<>~!])/', '\\\\$1', $text);
    }

    /**
     * Standard less what was paid for the item, in the currency paid. A
     * foreign order converts Standard at its own quote, the conversion its
     * price was made with (PR 7-prep B3); `selling_price` is its MYR book.
     */
    private static function memberSaving(Order $order): Charge
    {
        $selling = $order->chargeMoney()['selling'];

        return new Charge($selling->currency, RegionPrice::ofOrder($order)->convert((int) $order->normal_selling_price) - $selling->minor);
    }
}
