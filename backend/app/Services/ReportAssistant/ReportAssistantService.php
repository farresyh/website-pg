<?php

namespace App\Services\ReportAssistant;

use App\Models\AdminUser;
use App\Models\ReportAssistantAuditLog;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\PlacedVia;
use App\Services\Pricing\PricingBasis;
use App\Services\ReportAssistant\Gemini\GeminiClient;
use App\Support\MalaysiaTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * ADR-087 — orchestrates a single question through the assistant's two-
 * turn Gemini exchange, the SqlGuard-checked query against the curated
 * views, and the audit log (decision 8). Chat history is entirely
 * caller-supplied per request (decision 7: session-scoped only, never
 * persisted server-side) — this service holds no state between calls.
 *
 * Flow:
 *  1. "Planning" turn — Gemini sees the schema + conversation history
 *     and replies with structured JSON: either a SELECT to run, or a
 *     direct answer for a question that needs no data (pure strategy
 *     talk, or a follow-up already answerable from history).
 *  2. If a query was planned, it's SqlGuard-sanitized and run on the
 *     read-only `report_assistant` connection; a rejected/failed query
 *     is reported back to Gemini as an error, never silently retried
 *     with a broadened scope.
 *  3. "Answering" turn — Gemini sees the actual query result (or the
 *     direct answer from step 1) and writes the reply, per decision 5's
 *     grounding policy: every data claim must trace to what was
 *     actually queried, opinion/strategy may draw on outside knowledge
 *     but must read as separate from the data-sourced part.
 */
final class ReportAssistantService
{
    private const ROW_LIMIT = 200;

    /** Audit log keeps only a sample of the result set, not the full rows. */
    private const AUDIT_SAMPLE_ROWS = 20;

    /** Placeholders filled from the enums by `schemaDescription()`, so the list can't go stale. */
    private const SCHEMA_DESCRIPTION = <<<'SCHEMA'
        You may query ONLY these three read-only SQL views. No other table exists to you.

        llm_report_orders — one row per successfully PAID order (already filtered to
        is_test=false, payment_status=paid, paid_at IS NOT NULL). Money columns are
        integer sen (divide by 100 for Ringgit). Never sum final_amount alongside
        platform_profit/affiliate_profit from a JOIN — they are already correct,
        per-order columns here, pre-computed from the ledger so you cannot
        double-count them; just aggregate the columns directly.
          - order_id, order_number, paid_at_kl (Asia/Kuala_Lumpur datetime)
          - recognised_at_kl (Asia/Kuala_Lumpur datetime the order became revenue: delivered, or a
            partial delivery settled; null while it is not yet delivered, or if it failed)
          - placed_via, one of: {placed_via_values} (the channel: storefront checkout, Reseller API, reseller WhatsApp bot, reseller portal)
          - customer_email_masked, customer_phone_masked (masked: never the full contact, ADR-155)
          - customer_key (one value per buyer email: count DISTINCT customer_key for unique or repeat customers)
          - game_id, game_name, package_id, package_name
          - payment_method (e.g. fpx)
          - pricing_basis, one of: {pricing_basis_values} ('standard' = retail storefront,
            'member' = member price, 'affiliate' = an affiliate's whitelabel storefront,
            'reseller-wallet' = a prepaid-wallet Reseller order, 'fixed' = a joki
            (rank-boosting) order, whose cost is the penjoki's agreed payout,
            'night-market' = a weekend Night Market card price on an owned brand)
          - delivery_status, one of: {delivery_status_values}
          - affiliate_id, affiliate_name (the storefront brand the order was sold on, the primary brand
            included; null for a reseller-wallet order, which belongs to its reseller only, so
            per-affiliate and per-reseller figures never overlap)
          - wallet_reseller_id, reseller_name (a prepaid-wallet Reseller order; null = not one)
          - supplier_id, supplier_name (which supplier fulfilled this order)
          - cost_price (the supplier cost as a checkout ESTIMATE, sen, frozen when the order was
            placed; the real supplier charge at delivery can differ and is already reflected in
            platform_profit — never treat cost_price as what the order actually cost. Use
            llm_report_catalog for today's cost)
          - cost_rate, 'market' or 'landed': what the order's cost and profit rest on. 'landed'
            (from 2026-11) = what the supplier deposit really cost, transfer fees and the bank's
            exchange spread included. 'market' (older orders) = the market mid-rate, which
            understated a foreign-currency supplier's cost (about 6% for Digiflazz in October 2026),
            so their platform_profit is higher than what was really earned. When a period mixes
            both, say so; the exact month figure is the Monthly Accounting Summary's operating
            profit, not a sum of platform_profit
          - transaction_fee, voucher_discount (sen)
          - promo_discount_sen (a promo code's discount, sen, from a KOL code or an event promo; already taken off selling_price,
            so never subtract it again)
          - affiliate_markup_pct, wholesale_markup_pct (percent, whichever channel applied)
          - final_amount (what the customer paid, sen, before any wallet refund)
          - wallet_refund (sen credited back to a reseller's wallet for this order; 0 if none)
          - net_sales (final_amount - wallet_refund, sen)
          - normal_selling_price (the standard price a discounted order would have paid, sen: set for 'member' and 'night-market' orders; null for standard orders)
          - selling_price (sen)
          - platform_profit, affiliate_profit (earned, from the ledger, sen; 0 if not yet delivered
            or failed — already net of affiliate share, vouchers and combo legs, and of the real
            supplier cost on the order's cost_rate; never of CHIP fees, bank transfer fees or
            business expenses)
          - region ('MY', 'SG' or 'PH': where the customer bought) and currency ('MYR', 'SGD',
            'PHP'). Every sen column above is the MYR book, whatever the region.
          - charged_minor (a foreign order only: what the customer paid in their own currency, in
            its minor unit: cents for SGD, centavos for PHP; null for a Malaysian order)
          - settled_sen (the MYR the payment gateway paid for this order, before its fee; null until
            it settles)
          - fx_difference_sen (a foreign order only: settled MYR less the booked MYR, the conversion
            the gateway gave against our daily quote; null until settled, 0 for MYR). NOT inside
            platform_profit: profit on foreign orders including FX = SUM(platform_profit) +
            SUM(fx_difference_sen). The books file FX by settlement date, so a month's FX line can
            differ from rows grouped by paid_at_kl.
          Use the Reports page's definitions, so answers match it:
            sales/revenue = SUM(net_sales) over every row, failed orders included (a failed
            retail order's money is kept as store credit; a refunded wallet order nets to 0);
            profit = SUM(platform_profit), filed by recognised_at_kl (profit is earned when the order
            is delivered, so "profit in September" means rows whose recognised_at_kl is in September,
            not paid_at_kl); margin % = that profit / SUM(net_sales) * 100.
          Never compute profit or margin yourself from cost_price/final_amount/transaction_fee.
          platform_profit is per order and BEFORE reseller rebates (ADR-139): a month-level
            reduction of revenue that is in no view here. When you report profit, say it is before
            reseller rebates and that the Monthly Summary has the figure after them.

        llm_report_membership_fees — one row per membership subscription/renewal fee
        actually booked (ledger type=membership_fee).
          - fee_id, created_at_kl (Asia/Kuala_Lumpur datetime), amount (sen, the MYR book in every region)
          - membership_id, affiliate_id, affiliate_name
          - member_email_masked (masked), region (the membership's current region: 'MY', 'SG' or 'PH'), plan_id, plan_name

        llm_report_catalog — one row per Package, CURRENT catalog state (not historical —
        a package's cost/price can change over time via the weekly price sync; this is
        "as of right now", not "as of any particular past order"). Use this for "what
        does X cost today" / "which supplier" / "what's our current markup" questions;
        for a specific past order's actual margin, use llm_report_orders.platform_profit (and
        affiliate_profit), never its cost_price.
          - package_id, package_name, denomination, is_active, sort_order
          - cost_price, standard_selling_price, markup_percent (sen/percent, current)
          - game_id, game_name, category
          - supplier_id, supplier_name
          - raw_price, raw_currency (the supplier's own listed price/currency before
            conversion to MYR sen; null if this package isn't matched to a synced
            supplier product)

        The views below (ADR-155) keep timestamps in UTC; add 8 hours for Malaysia time.

        llm_report_supplier_products — every product a supplier lists, as last synced.
          - supplier_product_id, supplier_name, sku, name, category_raw, group_label, type
          - price_sen (MYR sen at landed cost), raw_price, raw_currency (the supplier's own price)
          - status_raw ('active', 'inactive' = off at the seller, 'off_in_panel' = switched off in our supplier panel), status_since, last_synced_at

        llm_report_price_changes — price changes the weekly sync proposed for a package.
          - price_change_id, price_sync_run_id, package_id, package_name, game_name, status ('pending', 'approved', 'rejected')
          - old_cost_price, proposed_cost_price, old_standard_selling_price, proposed_standard_selling_price (sen), created_at, updated_at

        llm_report_seller_decisions — the Digiflazz seller optimizer's decision per SKU per run.
          - decision_id, run_id, run_mode, run_started_at, package_id, game_id, game_name, sku, action, reason, outcome
          - from_seller, from_price_idr, to_seller, to_price_idr, pricelist_price_idr (rupiah), units_30d, estimated_monthly_saving_sen

        llm_report_vouchers — store-credit vouchers (never their codes).
          - voucher_id, source, status, currency, amount, remaining (MYR sen book, also for a foreign voucher)
          - expires_at, revoked_at, order_id, affiliate_id, campaign_id, created_at
          - charged_affiliate_id: the affiliate whose balance paid for it (null: not an affiliate's cost)

        llm_report_memberships — one row per membership.
          - membership_id, member_email_masked, plan_name, status, region, affiliate_id, cycle_started_at, quota_remaining_minor, expires_at, created_at

        llm_report_campaigns — campaign_id, name, affiliate_id, affiliate_name, ended_at, created_at

        llm_report_partner_balances — each affiliate's earnings balance and each reseller's Purchase Balance, from the ledger.
          - owner_type ('affiliate' or 'reseller_wallet'), owner_id, name, status, is_owned_brand, balance (sen)

        Rules: SELECT statements only (a leading WITH/CTE is fine), single statement, no
        other table/view name may appear anywhere in the query (including subqueries or
        CTEs). A LIMIT is added automatically if you omit one; don't rely on being able
        to fetch more than a couple hundred rows — aggregate in SQL (GROUP BY/SUM/COUNT),
        don't ask for raw rows to aggregate yourself.
        SCHEMA;

    private static function schemaDescription(): string
    {
        $quoted = fn (array $cases): string => implode(', ', array_map(fn ($c) => "'{$c->value}'", $cases));

        return strtr(self::SCHEMA_DESCRIPTION, [
            '{pricing_basis_values}' => $quoted(PricingBasis::cases()),
            '{placed_via_values}' => $quoted(PlacedVia::cases()),
            '{delivery_status_values}' => $quoted(DeliveryStatus::cases()),
        ]);
    }

    /**
     * Found live 2026-09-12: without this, Gemini defaulted to
     * PostgreSQL-flavored SQL (`date_trunc()`, `AT TIME ZONE`) that
     * doesn't exist on either engine this app actually runs on — the
     * query failed at execution, not because of missing/wrong data.
     * Telling it the real dialect + today's date up front lets it use
     * plain datetime-string comparisons on `paid_at_kl`/`created_at_kl`
     * (already pre-converted to Asia/Kuala_Lumpur) instead of reaching
     * for a date-truncation function at all.
     */
    private function dialectNote(string $driver): string
    {
        $today = now(MalaysiaTime::TIMEZONE)->toDateTimeString();
        $engine = $driver === 'sqlite' ? 'SQLite' : 'MySQL';

        return "Today's date/time in Asia/Kuala_Lumpur is {$today}. SQL dialect: {$engine}. "
            .'Do NOT use date_trunc(), EXTRACT(), or "AT TIME ZONE" — none of those exist here '
            .'(that is PostgreSQL syntax). paid_at_kl/created_at_kl are already plain datetime '
            .'values in Asia/Kuala_Lumpur — filter "this month"/"today"/a date range with plain '
            .'comparisons against a literal datetime string (e.g. paid_at_kl >= \'2026-09-01 00:00:00\'), '
            .'computed from the date given above, rather than a date-truncation function.';
    }

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly SqlGuard $guard,
        private readonly string $connection = 'report_assistant',
    ) {}

    /**
     * @param  array<int, array{question: string, answer: string}>  $history
     * @return array{answer: string, sql: ?string, row_count: ?int}
     */
    public function ask(AdminUser $admin, string $question, array $history): array
    {
        $turns = $this->buildHistoryTurns($history, $question);

        $plan = $this->plan($turns);

        $sql = null;
        $rows = [];
        $rowCount = null;
        $queryError = null;

        if (($plan['needs_query'] ?? false) === true && ! empty($plan['sql'])) {
            try {
                ['sql' => $sql, 'rows' => $rows] = $this->runQuery((string) $plan['sql'], self::ROW_LIMIT);
                $rowCount = count($rows);
            } catch (UnsafeSqlException $e) {
                $queryError = $e->getMessage();
            } catch (Throwable $e) {
                Log::warning('report-assistant.query_failed', ['sql' => $sql, 'error' => $e->getMessage()]);
                $queryError = 'The query could not be run against the data.';
            }
        }

        $answer = $this->answer($question, $plan, $rows, $queryError);

        ReportAssistantAuditLog::query()->create([
            'admin_user_id' => $admin->id,
            'question' => $question,
            'generated_sql' => $sql,
            'row_count' => $rowCount,
            'result_sample' => $rows === [] ? null : array_slice($rows, 0, self::AUDIT_SAMPLE_ROWS),
            'answer' => Str::limit($answer, 10000, ''),
            'error' => $queryError,
        ]);

        return ['answer' => $answer, 'sql' => $sql, 'row_count' => $rowCount];
    }

    /**
     * One guarded, read-only query over the llm_report_* views: SqlGuard,
     * then the `report_assistant` credential, at most 10 seconds on MySQL.
     * Shared with the admin MCP server's SQL tool (ADR-155 decision 11).
     *
     * @return array{sql: string, rows: list<array<string, mixed>>}
     *
     * @throws UnsafeSqlException
     */
    public function runQuery(string $sql, int $rowLimit): array
    {
        $sql = $this->guard->sanitize($sql, $rowLimit);
        $db = DB::connection($this->connectionName());

        if ($db->getDriverName() === 'mysql') {
            $db->statement('SET SESSION max_execution_time = 10000');
        }

        return ['sql' => $sql, 'rows' => array_map(fn ($row) => (array) $row, $db->select($sql))];
    }

    /** The views' columns, as the planner and the MCP SQL tool describe them. */
    public static function describeViews(): string
    {
        return self::schemaDescription();
    }

    /**
     * The dedicated `report_assistant` connection (decision 1's read-
     * only DB-credential backstop) only meaningfully differs from the
     * app's own connection on MySQL — sqlite has no user-based GRANTs,
     * and a second `sqlite ':memory:'` connection is actually a
     * *different*, empty in-memory database from the app's own (each
     * `:memory:` handle is isolated), which would silently see none of
     * the app's data. On sqlite (the fast test suite, and any local dev
     * setup still on sqlite), fall back to the app's default connection
     * — SqlGuard's parse-check is the only guardrail there, same as it
     * always is defense-in-depth alongside decision 1's credential.
     */
    private function connectionName(): string
    {
        return config('database.default') === 'sqlite' ? 'sqlite' : $this->connection;
    }

    /**
     * @param  array<int, array{role: 'user'|'model', text: string}>  $turns
     * @return array{needs_query?: bool, sql?: string, direct_answer?: string}
     */
    private function plan(array $turns): array
    {
        $driver = DB::connection($this->connectionName())->getDriverName();

        $systemPrompt = self::schemaDescription()."\n\n".$this->dialectNote($driver)."\n\n"
            .'You are the planning step of a two-step pipeline for a business-reports '
            .'assistant. Given the conversation, reply with ONLY a JSON object: '
            .'{"needs_query": boolean, "sql": string|null, "direct_answer": string|null}. '
            .'Set needs_query=true and give a single SELECT in "sql" whenever the '
            .'question asks about actual sales/profit/order/membership-fee data — even '
            .'a follow-up. Set needs_query=false and give "direct_answer" only for pure '
            .'marketing/strategy discussion needing no figures, or something already '
            .'fully answered earlier in this conversation. Never invent a figure in '
            .'"direct_answer" — if a number is needed, query for it instead.';

        $raw = $this->gemini->generate($systemPrompt, $turns, 'application/json');
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : ['needs_query' => false, 'direct_answer' => null];
    }

    /**
     * @param  array<int, array{needs_query?: bool, sql?: string, direct_answer?: string}>  $plan
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function answer(string $question, array $plan, array $rows, ?string $queryError): string
    {
        $systemPrompt = 'You are a business-reports assistant for a game top-up '
            .'reseller platform. GROUNDING POLICY: every number, ranking, or trend you '
            .'state must come from the query result given to you below — never present '
            .'a figure you were not actually given. You may add general marketing/'
            .'business-strategy knowledge on top of the data, but make clear that part '
            .'is your own reasoning/advice, not something read from the database. '
            .'Reply in the same language the admin is writing in. Money figures below '
            .'are in sen — convert to Ringgit (divide by 100) when you state them.';

        $context = match (true) {
            $queryError !== null => "The planned query failed: {$queryError}. Tell the admin plainly that this question couldn't be answered from the data and why, without guessing a number.",
            $rows !== [] => 'Query result (JSON rows): '.json_encode($rows, JSON_UNESCAPED_UNICODE),
            ! empty($plan['sql']) => 'The query returned no rows — say so plainly rather than inventing a figure.',
            default => 'No query was needed for this turn. Direct note: '.($plan['direct_answer'] ?? ''),
        };

        $turns = [
            ['role' => 'user', 'text' => $question],
            ['role' => 'user', 'text' => $context],
        ];

        return trim($this->gemini->generate($systemPrompt, $turns));
    }

    /**
     * @param  array<int, array{question: string, answer: string}>  $history
     * @return array<int, array{role: 'user'|'model', text: string}>
     */
    private function buildHistoryTurns(array $history, string $question): array
    {
        $turns = [];

        foreach ($history as $turn) {
            $turns[] = ['role' => 'user', 'text' => (string) ($turn['question'] ?? '')];
            $turns[] = ['role' => 'model', 'text' => (string) ($turn['answer'] ?? '')];
        }

        $turns[] = ['role' => 'user', 'text' => $question];

        return $turns;
    }
}
