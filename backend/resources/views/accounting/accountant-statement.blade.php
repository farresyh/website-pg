@php
    // ADR-083 2026-12-09 addendum, decisions 1, 4, 27: one of the accountant's statements, drawn from the journals.
    $rm = fn (?int $sen) => $sen === null ? '–' : ($sen < 0 ? '(' : '').number_format(abs($sen) / 100, 2).($sen < 0 ? ')' : '');
    $title = $kind === 'profit_and_loss' ? 'Profit and loss' : 'Balance sheet';
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $title }} {{ $s['label'] }}</title>
<style>
    @page { margin: 36px 40px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1b1b1f; }
    h1 { font-size: 18px; margin: 0; }
    .muted { color: #5c5c66; }
    table { width: 100%; border-collapse: collapse; margin-top: 14px; }
    td, th { padding: 4px 6px; text-align: left; }
    th { border-bottom: 1px solid #1b1b1f; font-size: 8.5px; }
    .num { text-align: right; white-space: nowrap; width: 90px; }
    .code { width: 60px; color: #5c5c66; }
    tr.section td { font-weight: bold; padding-top: 12px; }
    tr.total td { font-weight: bold; border-top: 1px solid #1b1b1f; }
    tr.grand td { font-weight: bold; border-top: 1px solid #1b1b1f; border-bottom: 3px double #1b1b1f; }
    .flag { margin-top: 10px; padding: 7px 9px; border: 1px solid #b3261e; color: #b3261e; }
    .note { margin-top: 12px; font-size: 8.5px; line-height: 1.5; }
</style>
</head>
<body>
<h1>{{ $company }} — {{ $title }}</h1>
<p class="muted">
    @if($kind === 'profit_and_loss')
        {{ $s['label'] }}. Year to date from {{ $s['year_start'] }}. Ringgit Malaysia; brackets are negative.
    @else
        At the end of {{ $s['label'] }}. Ringgit Malaysia; brackets are negative.
    @endif
</p>
@if($s['retro'])
    <p class="flag">This month was closed before the journal was frozen with the close; its journal was built from the close's frozen figures when this pack was made.</p>
@endif
@foreach($s['warnings'] as $w)
    <p class="flag">{{ $w }}</p>
@endforeach

@if($kind === 'profit_and_loss')
    @php $p = $s['profit_and_loss']; $hasPrev = $s['previous_label'] !== null; @endphp
    <table>
        <tr><th class="code">Code</th><th>Account</th><th class="num">{{ $s['label'] }}</th>@if($hasPrev)<th class="num">{{ $s['previous_label'] }}</th>@endif<th class="num">Year to date</th></tr>
        @foreach($p['sections'] as $i => $section)
            <tr class="section"><td colspan="{{ $hasPrev ? 5 : 4 }}">{{ $section['title'] }}</td></tr>
            @foreach($section['rows'] as $r)
                <tr><td class="code">{{ $r['code'] }}</td><td>{{ $r['account'] }}</td><td class="num">{{ $rm($r['month']) }}</td>@if($hasPrev)<td class="num">{{ $rm($r['previous']) }}</td>@endif<td class="num">{{ $rm($r['ytd']) }}</td></tr>
            @endforeach
            <tr class="total"><td></td><td>Total {{ strtolower($section['title']) }}</td><td class="num">{{ $rm($section['total']['month']) }}</td>@if($hasPrev)<td class="num">{{ $rm($section['total']['previous']) }}</td>@endif<td class="num">{{ $rm($section['total']['ytd']) }}</td></tr>
            @if($i === 1)
                <tr class="total"><td></td><td>Gross profit</td><td class="num">{{ $rm($p['gross_profit']['month']) }}</td>@if($hasPrev)<td class="num">{{ $rm($p['gross_profit']['previous']) }}</td>@endif<td class="num">{{ $rm($p['gross_profit']['ytd']) }}</td></tr>
            @endif
        @endforeach
        <tr class="grand"><td></td><td>Profit before tax</td><td class="num">{{ $rm($p['profit_before_tax']['month']) }}</td>@if($hasPrev)<td class="num">{{ $rm($p['profit_before_tax']['previous']) }}</td>@endif<td class="num">{{ $rm($p['profit_before_tax']['ytd']) }}</td></tr>
    </table>
    <p class="note muted">Income tax is computed at the year end (decision 23). Contra-revenue lines (KOL promo discounts, marketing vouchers, reseller rebates) read negative under Income.</p>
@else
    @php $b = $s['balance_sheet']; $hasPrev = $s['previous_label'] !== null; @endphp
    <table>
        <tr><th class="code">Code</th><th>Account</th><th class="num">{{ $s['label'] }}</th>@if($hasPrev)<th class="num">{{ $s['previous_label'] }}</th>@endif</tr>
        @foreach($b['sections'] as $section)
            <tr class="section"><td colspan="{{ $hasPrev ? 4 : 3 }}">{{ $section['title'] }}</td></tr>
            @foreach($section['rows'] as $r)
                <tr><td class="code">{{ $r['code'] }}</td><td>{{ $r['account'] }}</td><td class="num">{{ $rm($r['now']) }}</td>@if($hasPrev)<td class="num">{{ $rm($r['previous']) }}</td>@endif</tr>
            @endforeach
            <tr class="total"><td></td><td>Total {{ strtolower($section['title']) }}</td><td class="num">{{ $rm($section['total']['now']) }}</td>@if($hasPrev)<td class="num">{{ $rm($section['total']['previous']) }}</td>@endif</tr>
        @endforeach
        <tr class="grand"><td></td><td>Assets − liabilities − equity</td><td class="num">{{ $rm($b['check']['now']) }}</td>@if($hasPrev)<td class="num">{{ $rm($b['check']['previous']) }}</td>@endif</tr>
    </table>
    <p class="note muted">Envelopes are management allocations of the company's funds, not accounts; they appear only in the month-end pack's summary (decision 10). The supplier prepaid balance is at historical cost (decision 15).</p>
@endif
</body>
</html>
