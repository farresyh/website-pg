<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Commission Statement {{ $s['number'] }}</title>
<style>
    @page { margin: 40px 44px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1b1b1f; }
    h1 { font-size: 22px; margin: 0; }
    .muted { color: #5c5c66; }
    table { width: 100%; border-collapse: collapse; }
    .meta td { padding: 2px 0; vertical-align: top; }
    .meta td.k { width: 120px; color: #5c5c66; }
    .parties { margin-top: 26px; }
    .parties td { vertical-align: top; width: 50%; line-height: 1.5; }
    .headline { font-size: 15px; font-weight: bold; margin: 30px 0 12px; }
    .items th { text-align: left; padding: 6px 8px; border-bottom: 1px solid #1b1b1f; font-size: 10px; }
    .items td { padding: 7px 8px; border-bottom: 1px solid #e3e3e8; }
    .items tr.sub td { font-weight: bold; }
    .items tr.total td { font-weight: bold; border-bottom: 0; border-top: 1px solid #1b1b1f; }
    .items .num { text-align: right; }
    .indent { padding-left: 22px !important; }
    .note { margin-top: 30px; font-size: 10px; line-height: 1.5; }
    @if($long)
    .items { table-layout: fixed; }
    .items td { overflow-wrap: anywhere; }
    .items tr > :nth-child(1) { width: 55%; }
    .items tr > :nth-child(2) { width: 9%; }
    .items tr > :nth-child(3) { width: 18%; }
    .items tr > :nth-child(4) { width: 18%; }
    @endif
</style>
</head>
<body>
@php($rm = fn (int $sen) => ($sen < 0 ? '-' : '').'RM '.number_format(abs($sen) / 100, 2))
{{-- App\Support\LongPdf calls this once per batch of a long list of adjustments: the top on the first, the closing balance on the last. --}}
@if($first)
@include('pdf.letterhead', ['title' => 'Commission Statement'])

<table class="meta" style="margin-top: 14px;">
    <tr><td class="k">Statement number</td><td>{{ $s['number'] }}</td></tr>
    <tr><td class="k">Period</td><td>{{ $s['month_label'] }} (Malaysia time)</td></tr>
</table>

<table class="parties">
    <tr>
        <td>@include('pdf.seller')</td>
        <td>
            <strong>Statement for</strong><br>
            {{ $s['affiliate'] }}<br>
            @if($s['bank']) {{ $s['bank']['name'] }} {{ $s['bank']['account'] }}<br>{{ $s['bank']['holder'] }} @endif
        </td>
    </tr>
</table>

<div class="headline">{{ $rm($s['commission_sen']) }} commission earned in {{ $s['month_label'] }}</div>
@endif

<table class="items">
    @if($first)
    <tr><th>Description</th><th class="num">Orders</th><th class="num">Order amount</th><th class="num">Amount</th></tr>
    <tr class="sub"><td>Opening balance</td><td></td><td></td><td class="num">{{ $rm($s['opening_sen']) }}</td></tr>
    @foreach($s['by_rate'] as $r)
        <tr>
            <td class="indent">Commission at {{ $r['rate'] === '-' ? 'an unknown' : rtrim(rtrim($r['rate'], '0'), '.').'%' }} markup</td>
            <td class="num">{{ $r['orders'] }}</td>
            <td class="num">{{ $rm($r['order_amount_sen']) }}</td>
            <td class="num">{{ $rm($r['commission_sen']) }}</td>
        </tr>
    @endforeach
    @if($s['promo_discounts_sen'] !== 0)
        <tr><td class="indent">Promo discounts you paid for</td><td></td><td></td><td class="num">{{ $rm($s['promo_discounts_sen']) }}</td></tr>
    @endif
    @foreach($s['tier_fees'] as $fee)
        <tr><td class="indent">Tier fee, {{ \Illuminate\Support\Carbon::parse($fee['date'])->format('j M Y') }}</td><td></td><td></td><td class="num">{{ $rm($fee['amount_sen']) }}</td></tr>
    @endforeach
    @foreach($s['payouts'] as $payout)
        <tr><td class="indent">Payout #{{ $payout['ticket'] }}, approved {{ \Illuminate\Support\Carbon::parse($payout['date'])->format('j M Y') }}</td><td></td><td></td><td class="num">{{ $rm($payout['amount_sen']) }}</td></tr>
    @endforeach
    @endif
    @foreach($adjustments as $index => $adj)
        <tr data-line="{{ $index }}"><td class="indent">Adjustment, {{ \Illuminate\Support\Carbon::parse($adj['date'])->format('j M Y') }}: {{ $adj['reason'] }}@if($adj['order']) ({{ $adj['order'] }})@endif</td><td></td><td></td><td class="num">{{ $rm($adj['amount_sen']) }}</td></tr>
    @endforeach
    @if($last)
    <tr class="total"><td>Closing balance</td><td></td><td></td><td class="num">{{ $rm($s['closing_sen']) }}</td></tr>
    @endif
</table>

@if($last)
<p class="note">
    @if($s['note']['kind'] === 'ticket')
        Payout ticket #{{ $s['note']['ticket'] }}: {{ $rm($s['note']['amount_sen']) }}.@if($s['note']['remaining_sen'] !== 0) {{ $rm($s['note']['remaining_sen']) }} remains in the balance.@endif
    @elseif($s['note']['kind'] === 'below_min')
        No payout: the balance is below the {{ $rm($s['note']['minimum_sen']) }} minimum. It carries forward to the next payout.
    @else
        No payout ticket was opened from this balance. It carries forward to the next payout.
    @endif
</p>

<p class="note muted">
    Commission is your markup on each delivered order, counted on the day the order is delivered{{ $s['promo_discounts_sen'] !== 0 ? ', less the promo discounts your balance paid for' : '' }}. The order list is in the Order details (CSV) download.
    A payout leaves the balance on the statement of the month it is approved.
</p>
@endif
</body>
</html>
