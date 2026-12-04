@php
    use App\Services\Accounting\MonthEndPackLabels;
    $rm = fn ($sen) => ($sen < 0 ? '(' : '').'RM '.number_format(abs((int) $sen) / 100, 2).($sen < 0 ? ')' : '');
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Month-end pack {{ $label }}</title>
<style>
    @page { margin: 36px 40px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1b1b1f; }
    h1 { font-size: 20px; margin: 0; }
    h2 { font-size: 13px; margin: 22px 0 6px; }
    .muted { color: #5c5c66; }
    table { width: 100%; border-collapse: collapse; }
    .meta td { padding: 2px 0; vertical-align: top; }
    .meta td.k { width: 150px; color: #5c5c66; }
    .rows td, .rows th { padding: 4px 6px; border-bottom: 1px solid #e3e3e8; text-align: left; }
    .rows th { border-bottom: 1px solid #1b1b1f; font-size: 8.5px; }
    .num { text-align: right !important; white-space: nowrap; }
    tr.total td { font-weight: bold; border-top: 1px solid #1b1b1f; }
    .flag { margin-top: 10px; padding: 7px 9px; border: 1px solid #b3261e; color: #b3261e; }
    .note { margin-top: 8px; font-size: 8.5px; line-height: 1.5; }
    .page { page-break-before: always; }
</style>
</head>
<body>
<h1>Month-end pack — {{ $label }}</h1>
<table class="meta" style="margin-top: 10px;">
    <tr><td class="k">Version</td><td>{{ $version }}</td></tr>
    <tr><td class="k">Month closed</td><td>{{ $closedAt->format('j F Y, H:i') }} (Kuala Lumpur) by {{ $close->closedBy?->name ?? 'admin' }}</td></tr>
    <tr><td class="k">Pack built</td><td>{{ $builtAt->format('j F Y, H:i') }} (Kuala Lumpur)</td></tr>
    <tr><td class="k">Money records needing proof</td><td>{{ $proofCount }}, of which without proof: {{ $proofGaps }}</td></tr>
</table>
@if($retro)
    <p class="flag">This month was closed before the rows behind each balance were frozen with the close. The balance listings in this pack were rebuilt when it was made; any difference from the close's own figures is on the last page.</p>
@endif

<h2>Monthly Summary (as frozen at the close)</h2>
<table class="rows">
    <tr><th>Line</th><th class="num">Amount</th></tr>
    @foreach($profit as $key => $value)
        <tr @if($key === 'operating_profit_sen') class="total" @endif>
            <td>{{ MonthEndPackLabels::profit($key) }}</td>
            <td class="num">{{ str_ends_with($key, '_count') ? $value : $rm($value) }}</td>
        </tr>
    @endforeach
</table>
<p class="note muted">Operating profit is what the close allocates to the envelopes: revenue + membership − COGS ± payment processing − bank fees − affiliate commission + tier fees + voucher breakage − admin-issued vouchers ± supplier corrections − rebates + rebate breakage. Top-ups, pay-after payments, store credit and wallet balance lines are information only. Prior-month adjustment: {{ $rm($close->prior_adjustment_sen) }}. Allocated: {{ $rm($close->allocated_sen) }}.</p>

<h2 class="page">Where the money is at the month end</h2>
<table class="rows">
    <tr><th>Cash accounts (as entered at the close)</th><th class="num">Amount</th></tr>
    @foreach($close->cash_balances as $b)
        <tr><td>{{ $b['name'] }}</td><td class="num">{{ $rm($b['balance_sen']) }}</td></tr>
    @endforeach
</table>
<table class="rows" style="margin-top: 10px;">
    <tr><th>Assets</th><th class="num">Amount</th><th class="num">Its listing adds up to</th></tr>
    @foreach($equation['assets'] ?? [] as $key => $value)
        <tr><td>{{ MonthEndPackLabels::position($key) }}</td><td class="num">{{ $rm($value) }}</td><td class="num">{{ array_key_exists($key, $lineTotals) ? $rm($lineTotals[$key]) : '—' }}</td></tr>
    @endforeach
    <tr><th>Claims on that money</th><th class="num"></th><th class="num"></th></tr>
    @foreach($equation['claims'] ?? [] as $key => $value)
        <tr><td>{{ MonthEndPackLabels::position($key) }}</td><td class="num">{{ $rm($value) }}</td><td class="num">{{ array_key_exists($key, $lineTotals) ? $rm($lineTotals[$key]) : '—' }}</td></tr>
    @endforeach
    <tr class="total"><td>Gap (cash + assets − claims)</td><td class="num">{{ $rm($close->gap_sen) }}</td><td></td></tr>
</table>
@if($close->gap_note)
    <p class="note"><strong>Gap note written at the close:</strong> {{ $close->gap_note }}</p>
@endif
<p class="note muted">Each figure's rows are in 04-month-end-balances/. A figure and its listing always match on a month closed from December 2026; for an earlier month a mismatch is explained on the last page.</p>

<h2>Director accounts</h2>
<table class="rows">
    <tr><th>Director</th><th class="num">Opening</th><th class="num">Loans in</th><th class="num">Paid on behalf</th><th class="num">Repaid</th><th class="num">Company owes</th><th class="num">Share capital</th><th class="num">Distributions</th></tr>
    @foreach($directors as $d)
        <tr><td>{{ $d['director'] }}</td><td class="num">{{ $rm($d['opening_sen']) }}</td><td class="num">{{ $rm($d['loans_in_sen']) }}</td><td class="num">{{ $rm($d['paid_on_behalf_sen']) }}</td><td class="num">{{ $rm($d['repaid_sen']) }}</td><td class="num">{{ $rm($d['closing_sen']) }}</td><td class="num">{{ $rm($d['share_capital_sen']) }}</td><td class="num">{{ $rm($d['distributions_sen']) }}</td></tr>
    @endforeach
</table>

<h2>Supplier balances at the month end</h2>
<table class="rows">
    <tr><th>Supplier</th><th class="num">Supplier says</th><th class="num">Our ledger</th><th class="num">Difference</th><th>Source</th></tr>
    @if($suppliers === [])
        <tr><td colspan="5" class="muted">No API supplier had a balance with us this month.</td></tr>
    @endif
    @foreach($suppliers as $s)
        <tr><td>{{ $s['supplier'] }} ({{ $s['currency'] }})</td><td class="num">{{ $s['reported'] ?? 'not recorded' }}</td><td class="num">{{ $s['ledger'] }}</td><td class="num">{{ $s['difference'] ?? '' }}</td><td>{{ $s['source'] }}@if($s['note'])<br><span class="muted">{{ $s['note'] }}</span>@endif@if($s['in_flight'] !== [])<br><span class="muted">In flight: {{ implode(', ', $s['in_flight']) }}</span>@endif@foreach($s['reconciling'] ?? [] as $r)<br><span class="muted">{{ $r }}</span>@endforeach</td></tr>
    @endforeach
</table>
<p class="note muted">In the supplier's own currency. Expected causes of a difference: orders in flight (the supplier debits on acceptance, we record on success), a transfer in transit, or a drawdown that failed to record. Anything else is unexplained and is followed up.</p>

<h2 class="page">Differences from the close's own figures</h2>
@if($differences === [])
    <p>None: every figure recomputes to exactly what was frozen at the close.</p>
@else
    <table class="rows">
        <tr><th>Figure</th><th class="num">At the close</th><th class="num">Recomputed now</th><th class="num">Difference</th></tr>
        @foreach($differences as $d)
            <tr><td>{{ $d['what'] }}</td><td class="num">{{ $rm($d['frozen']) }}</td><td class="num">{{ $rm($d['recomputed']) }}</td><td class="num">{{ $rm($d['recomputed'] - $d['frozen']) }}</td></tr>
        @endforeach
    </table>
    <p class="note">The close's own figures are the record and are not changed. A difference here comes from a month closed before a later fix to how a figure is computed, or from something dated in this month after it was closed (carried into the next close as a prior-month adjustment).</p>
@endif
</body>
</html>
