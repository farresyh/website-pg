@php
    // ADR-083 2026-12-09 addendum, decisions 1, 4, 27: one of the accountant's statements, drawn from the journals.
    $rm = fn (?int $sen) => $sen === null ? '–' : ($sen < 0 ? '(' : '').number_format(abs($sen) / 100, 2).($sen < 0 ? ')' : '');
    $title = ['profit_and_loss' => 'Profit and loss', 'balance_sheet' => 'Balance sheet', 'cash_flow' => 'Cash flow statement', 'bank_reconciliation' => 'Bank reconciliation'][$kind];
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
    @if($kind === 'profit_and_loss' || $kind === 'cash_flow')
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
@elseif($kind === 'cash_flow')
    @php $c = $s['cash_flow']; $hasPrev = $s['previous_label'] !== null; $cols = $hasPrev ? 4 : 3; @endphp
    <table>
        <tr><th>Direct method</th><th class="num">{{ $s['label'] }}</th>@if($hasPrev)<th class="num">{{ $s['previous_label'] }}</th>@endif<th class="num">Year to date</th></tr>
        @foreach(['operating' => 'Operating activities', 'investing' => 'Investing activities', 'financing' => 'Financing activities'] as $section => $sectionTitle)
            <tr class="section"><td colspan="{{ $cols }}">{{ $sectionTitle }}</td></tr>
            @php $rows = array_filter($c['lines'], fn ($l) => $l['section'] === $section); @endphp
            @forelse($rows as $r)
                <tr><td>{{ $r['label'] }}</td><td class="num">{{ $rm($r['month']) }}</td>@if($hasPrev)<td class="num">{{ $rm($r['previous']) }}</td>@endif<td class="num">{{ $rm($r['ytd']) }}</td></tr>
            @empty
                <tr><td class="muted">None</td><td colspan="{{ $cols - 1 }}"></td></tr>
            @endforelse
            <tr class="total"><td>Net cash from {{ strtolower($sectionTitle) }}</td><td class="num">{{ $rm($c['sections'][$section]['month']) }}</td>@if($hasPrev)<td class="num">{{ $rm($c['sections'][$section]['previous']) }}</td>@endif<td class="num">{{ $rm($c['sections'][$section]['ytd']) }}</td></tr>
        @endforeach
        <tr class="total"><td>Net change in cash</td><td class="num">{{ $rm($c['change']['month']) }}</td>@if($hasPrev)<td class="num">{{ $rm($c['change']['previous']) }}</td>@endif<td class="num">{{ $rm($c['change']['ytd']) }}</td></tr>
        <tr><td>Cash at the start</td><td class="num">{{ $rm($c['cash_start']['month']) }}</td>@if($hasPrev)<td class="num">{{ $rm($c['cash_start']['previous']) }}</td>@endif<td class="num">{{ $rm($c['cash_start']['ytd']) }}</td></tr>
        <tr class="grand"><td>Cash at the end (the bank balances entered at the close)</td><td class="num">{{ $rm($c['cash_end']['month']) }}</td>@if($hasPrev)<td class="num">{{ $rm($c['cash_end']['previous']) }}</td>@endif<td class="num">{{ $rm($c['cash_end']['ytd']) }}</td></tr>
    </table>
    @if($c['non_cash'] !== [])
        <table>
            <tr><th>Not in the flows above: transactions that moved no cash this month (IAS 7.43)</th><th class="num">{{ $s['label'] }}</th></tr>
            @foreach($c['non_cash'] as $n)
                <tr><td>{{ $n['label'] }}</td><td class="num">{{ $rm($n['month']) }}</td></tr>
            @endforeach
        </table>
    @endif
    <p class="note muted">Each line is the month's journal lines for its accounts, so the statement adds up to the change in the bank balances by construction. Received from customers includes the payment processing fees customers paid, less the gateways' fees (decision 16). Cash is the bank accounts only; money paid by customers but not yet settled by a gateway is an asset in transit, not cash (decision 14).</p>
@elseif($kind === 'bank_reconciliation')
    @php $r = $s['bank_reconciliation']; @endphp
    <table>
        <tr><th>Bank account</th><th class="num">Start of the month</th><th class="num">End of the month (per the bank statement)</th></tr>
        @foreach($r['accounts'] as $a)
            <tr><td>{{ $a['name'] }}</td><td class="num">{{ $rm($a['start']) }}</td><td class="num">{{ $rm($a['end']) }}</td></tr>
        @endforeach
        <tr class="total"><td>Total</td><td class="num">{{ $rm(array_sum(array_column($r['accounts'], 'start'))) }}</td><td class="num">{{ $rm($r['cash']) }}</td></tr>
    </table>

    <table>
        <tr><th colspan="2">The cash the system expects at the month end</th><th class="num">Amount</th></tr>
        @foreach($r['claims'] as $key => $sen)
            <tr><td colspan="2">{{ \App\Services\Accounting\MonthEndPackLabels::position($key) }}</td><td class="num">{{ $rm($sen) }}</td></tr>
        @endforeach
        @foreach($r['assets'] as $key => $sen)
            <tr><td colspan="2">Less: {{ \App\Services\Accounting\MonthEndPackLabels::position($key) }}</td><td class="num">{{ $rm(-$sen) }}</td></tr>
        @endforeach
        <tr class="total"><td colspan="2">Cash the system expects</td><td class="num">{{ $rm($r['expected']) }}</td></tr>
        <tr><td colspan="2">Cash in the bank accounts</td><td class="num">{{ $rm($r['cash']) }}</td></tr>
        <tr class="grand"><td colspan="2">Difference (bank − expected)</td><td class="num">{{ $rm($r['gap']) }}</td></tr>
    </table>
    <p class="note">
        @if($r['gap'] === 0)
            The bank balances are fully explained.
        @else
            Why, as written at the close: {{ $r['gap_note'] ?? '(no note: under RM1)' }}
        @endif
        The reconciliation difference account's balance since the books began is {{ $rm($r['reconciliation_balance']) }} (debit positive): the difference with its sign turned.
    </p>

    @foreach($payouts as $gateway => $rows)
        <table>
            <tr><th>{{ $gateway }} payouts settled in the month: tick each against the bank statement</th><th class="num">Transactions</th><th class="num">Net paid out</th><th class="num">Bank amount recorded</th></tr>
            @forelse($rows as $p)
                <tr><td>Settlement {{ $p['settlement_id'] }}{{ $p['period'] ? ', '.$p['period'] : '' }}</td><td class="num">{{ $p['transactions'] }}</td><td class="num">{{ $rm($p['net_sen']) }}</td><td class="num">{{ $rm($p['bank_amount_recorded_sen']) }}</td></tr>
            @empty
                <tr><td class="muted" colspan="4">None recorded</td></tr>
            @endforelse
        </table>
    @endforeach
    <p class="note muted">The envelopes in the expected cash are the company's own funds as allocated by the directors: share capital, director loans and retained profit (decision 10). A gateway payout that reached the bank but is not recorded here shows as part of the difference (decision 33).</p>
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
