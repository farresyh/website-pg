@php
    // ADR-083 2026-12-09 addendum, decision 35: the policy text below is fixed and changes only by an addendum to
    // ADR-083; the facts (company, year end, accounts, cash accounts, gateways, suppliers) are read from the system.
    $rm = fn (int $sen) => ($sen < 0 ? '(' : '').'RM'.number_format(abs($sen) / 100, 2).($sen < 0 ? ')' : '');
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>README {{ $label }}</title>
<style>
    @page { margin: 36px 44px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1b1b1f; line-height: 1.5; }
    h1 { font-size: 18px; margin: 0 0 4px; }
    h2 { font-size: 12.5px; margin: 18px 0 4px; }
    p { margin: 4px 0; }
    ul { margin: 4px 0; padding-left: 16px; }
    li { margin: 2px 0; }
    .muted { color: #5c5c66; }
    table { width: 100%; border-collapse: collapse; margin-top: 6px; }
    td, th { padding: 3px 6px; text-align: left; border-bottom: 1px solid #e3e3e8; vertical-align: top; }
    th { border-bottom: 1px solid #1b1b1f; font-size: 8.5px; }
    .num { text-align: right; white-space: nowrap; }
    .flag { margin-top: 8px; padding: 6px 9px; border: 1px solid #b3261e; color: #b3261e; }
    .page { page-break-before: always; }
</style>
</head>
<body>
<h1>{{ $company }}: books for {{ $label }}</h1>
<p class="muted">README for the accountant. Generated with the month-end pack, version {{ $version }}, on {{ $builtAt->format('j F Y') }}.</p>
@if($retro)
    <p class="flag">{{ $label }} was closed before the journal was frozen with each close; this month's journal was built from the close's frozen figures when the pack was made.</p>
@endif
@foreach($warnings as $w)
    <p class="flag">{{ $w }}</p>
@endforeach

<h2>1. What is in this folder</h2>
<p>Read in this order:</p>
<ul>
    <li><b>profit-and-loss</b> (PDF): this month, last month and the year to date.</li>
    <li><b>balance-sheet</b> (PDF): at this month end and last month end.</li>
    <li><b>cash-flow</b> (PDF): direct method, with the transactions that moved no cash listed apart.</li>
    <li><b>bank-reconciliation</b> (PDF): the bank balances against the cash the system expects, and the payment gateways' payouts to tick against the bank statement.</li>
    <li><b>journal</b> (CSV): the month's summary journal, one line per account (and per supplier, KOL or gateway inside one). Debits equal credits. It is short enough for one SQL Account import file.</li>
    <li><b>trial-balance</b> (CSV): every account's balance at the month end.</li>
</ul>
<p>All four statements are drawn from the same journals, so they cannot disagree with each other. The rest of the pack (folders 01 to 11) holds the detail behind every figure: the transaction register, the envelope ledger, the month-end balance listings, the payment gateways' settlements, the supplier balances, the director accounts, the KOL and affiliate statements, and a proof for every payment. CHECKLIST.txt lists the documents from outside the system still to attach, and the records that have a written reason instead of a file.</p>

<h2>2. The company</h2>
<table>
    <tr><td style="width: 180px;">Company</td><td>{{ $company }}</td></tr>
    <tr><td>Incorporated</td><td>23 September 2026</td></tr>
    <tr><td>Business</td><td>Online reseller of game credits (top-ups) under the brand PekanGame, and through affiliate storefronts and resellers.</td></tr>
    <tr><td>Books start</td><td>1 September 2026, from zero. The first order and the first director loan are on 15 September 2026.</td></tr>
    <tr><td>First financial year ends</td><td>{{ $firstYearEnd->format('j F Y') }}; each later year ends 12 months after. Year to date in these statements counts from {{ $yearStart }}.</td></tr>
    <tr><td>Currency</td><td>Ringgit Malaysia. Every figure is already in ringgit when it reaches the journal; a supplier paid in a foreign currency is converted by its own ledger.</td></tr>
    <tr><td>Sales and service tax</td><td>Not registered.</td></tr>
</table>

<h2>3. How the books are kept</h2>
<p>The company's system records every sale, supplier deposit, payout and expense as it happens. At each month end a director closes the month: the system checks every figure, the bank balances are entered from the bank statements, and the month is frozen. Nothing in a closed month can change; a correction is made by reopening that month.</p>
<p>At the close the system writes one summary journal for the month and freezes it with the close. A balance-sheet account posts its movement for the month; a profit-and-loss account posts the month's figure. Whatever the system cannot explain goes to <b>Unexplained difference (suspense)</b> on the balance sheet, never to profit or loss, and stays there until its cause is recorded or the money is returned. The close is refused unless what it posts there equals the change in the cash difference the bank reconciliation shows. The codes and names below are set on the system's Chart of accounts page; renaming one never changes an amount.</p>
<p>The directors also set the company's money aside in internal <b>envelopes</b> (for example capital, marketing, savings). Envelopes are a management allocation of the company's own funds, never a location of money and never an account: they do not appear in the journal (folder 03 lists them).</p>

<h2 class="page">4. Accounting policies</h2>
<ul>
    <li><b>Accrual basis.</b> A sale is revenue when the order is delivered, not when it is paid. Money paid for an order not yet delivered is a liability, Orders paid, not delivered.</li>
    <li><b>Sales are gross, including affiliate storefronts.</b> The company is the merchant of record on every storefront: it takes the payment, delivers and compensates a failed order. The affiliate's share is an expense, Affiliate commission, kept apart so that you can treat the affiliate as principal instead (revenue would fall by the commission; profit is unchanged).</li>
    <li><b>Discounts and incentives reduce revenue.</b> A promo-code discount, a reseller rebate and a marketing voucher given to a customer are each posted against sales (contra-revenue), not as an expense. A marketing voucher is charged when it is issued; the unspent balance returns when it expires. A promo discount an affiliate pays for lowers sales and Affiliate commission by the same amount.</li>
    <li><b>Cash</b> is the bank accounts only, at the balances on the bank statements. Money a customer has paid but a payment gateway has not yet paid out is an asset, Payments in transit.</li>
    <li><b>Supplier deposits</b> are a prepayment for goods (Supplier prepaid), carried at historical cost from the deposits' own exchange rates. Cost of sales is each delivered order's cost at the deposit's funded rate, so there is no foreign exchange gain or loss to book on the deposit.</li>
    <li><b>Payment processing is one net account.</b> Customers pay a processing fee on top of the price; the gateway charges its own. The two are offset in Payment processing (net). The gross amounts are in the payment gateway folders if you want them split.</li>
    <li><b>KOL and PekanClip fees</b> are advertising in the month the service is given, whatever the payment date. Each KOL's balance is a prepayment when paid ahead and a payable when owed, never netted across KOLs.</li>
    <li><b>Membership</b> (a 30-day paid plan) is revenue when paid, without deferral: the amounts are small. To be revisited if membership passes about 5% of revenue.</li>
    <li><b>Small overheads</b> (software, professional fees and the like) are expensed when paid. Prepayments and accruals, such as a six-month subscription or a bill in arrears, are left to your year-end adjustments.</li>
    <li><b>Directors paying for the company.</b> An expense a director paid personally is posted as the expense and a loan from that director. It moved no company cash, so the cash flow statement lists it apart.</li>
    <li><b>Prior-period adjustments</b> go to retained earnings, never to suspense.</li>
    <li><b>Profit before tax.</b> Income tax is not computed monthly; it is left to the year end.</li>
</ul>

<h2>5. Accounts</h2>
<table>
    <tr><th style="width: 70px;">Code</th><th>Account</th><th style="width: 90px;">Type</th></tr>
    @foreach($accounts as $a)
        <tr><td>{{ $a['code'] }}</td><td>{{ $a['name'] }}</td><td>{{ str_replace('_', ' ', $a['type']) }}</td></tr>
    @endforeach
</table>

<h2 class="page">6. Bank accounts, payment gateways and suppliers</h2>
<table>
    <tr><th>Bank account</th><th style="width: 90px;">In use</th></tr>
    @foreach($cashAccounts as $c)
        <tr><td>{{ $c['name'] }}</td><td>{{ $c['is_active'] ? 'Yes' : 'No' }}</td></tr>
    @endforeach
</table>
<p class="muted">"Held by Farres (mixed)" is a director's personal account that held company money from September to November 2026 only, while the company's own account was being opened.</p>
<table>
    <tr><th>Payment gateway</th><th>What it does</th></tr>
    @foreach($gateways as $g)
        <tr><td>{{ $g }}</td><td>Takes customers' payments and pays them out to the company's bank account, less its fee.</td></tr>
    @endforeach
</table>
<table>
    <tr><th>Supplier</th><th style="width: 90px;">Currency</th></tr>
    @foreach($suppliers as $s)
        <tr><td>{{ $s['name'] }}</td><td>{{ $s['currency'] }}</td></tr>
    @endforeach
</table>

<h2>7. Before and around incorporation</h2>
<ul>
    <li><b>Pre-incorporation period.</b> Between 15 and 22 September 2026, before the company was incorporated on 23 September, there were sales, a RM500 director loan received into a director's personal account, and test payment fees. They are in the company's books from 1 September, on the basis that the company adopts them. Under the Companies Act 2016, section 65, the company is bound by a transaction made before incorporation once it ratifies it; no board resolution ratifying them has been passed yet. Please advise whether one is needed.</li>
    <li><b>Share capital.</b> RM1,000 was paid on 19 October 2026: Lokman RM400, Wheng RM400, Farres RM200, all transferred by Lokman (the directors settle between themselves). If the share register shows the shares issued earlier, on 23 September, the September balance sheet has an amount due from shareholders of RM1,000 that this journal does not post.</li>
    <li><b>The RM10.94 difference.</b> Two payment gateway payouts made before the company's account was opened (RM0.94 for order PG-PYAYMRYNUYV0 and RM10.00 for WT-AS8XRZN3LX) reached a director's personal account before the books began. It sits in Unexplained difference (suspense) from September and never touched the profit. The director returned RM10.94 to the company's Maybank account on 5 December 2026, which clears it in December.</li>
</ul>

<h2>8. The founder's test purchases</h2>
<p>To test the checkout, a director bought from the company's own store, paying from director-loan money. Each payment is an expense (Other) in the envelope ledger, and each delivered order is also revenue, as for any customer. They are listed so that you can judge them.</p>
<table>
    <tr><th>Month</th><th>What</th><th>Orders</th><th class="num">Paid</th></tr>
    <tr><td>September 2026</td><td>Eleven checkout and membership tests (envelope postings 14 to 24), including a RM20.90 membership</td><td>Not recorded in the postings</td><td class="num">{{ $rm(5150) }}</td></tr>
    <tr><td>October 2026</td><td>Checkout test, delivered (posting 27)</td><td>PG-TQBRVKT10XNL</td><td class="num">{{ $rm(5024) }}</td></tr>
    <tr><td>October 2026</td><td>Checkout test, failed and compensated with a store-credit voucher, so not revenue (posting 33)</td><td>PG-12A9VRY5KLCE</td><td class="num">{{ $rm(419) }}</td></tr>
    <tr><td>October 2026</td><td>Checkout test, delivered (posting 34)</td><td>PG-W1V5YM8Z7MYI</td><td class="num">{{ $rm(206) }}</td></tr>
    <tr><td>October 2026</td><td>Checkout test, delivered (posting 39, which replaced 37)</td><td>PG-YTVHCNMQ2SZX</td><td class="num">{{ $rm(157) }}</td></tr>
</table>

<h2>9. Questions for you</h2>
<ul>
    <li>Do you agree the company is principal on affiliate storefront sales (section 4)? If not, the Affiliate commission account is the amount to net against sales.</li>
    <li>Can the deposit with the supplier Digiflazz be withdrawn as cash? If it can, it may be a monetary asset rather than a prepayment for goods; the directors are checking with the supplier.</li>
    <li>Do you want payment processing split into fees received and fees paid?</li>
</ul>
</body>
</html>
