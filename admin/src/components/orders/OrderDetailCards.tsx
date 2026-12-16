/**
 * ADR-018 decision #8: extracted from the original admin/orders/page.tsx
 * so /admin/orders and /middleware/sandbox render an identical order
 * detail view instead of two independently-maintained copies drifting
 * apart over time.
 */
import { Tag } from "@/components/ui/tag";
import { User } from "@primeicons/react/user";
import { Box } from "@primeicons/react/box";
import { Tag as TagIcon } from "@primeicons/react/tag";
import { CreditCard } from "@primeicons/react/credit-card";
import { InfoCircle } from "@primeicons/react/info-circle";
import { PRICING_BASIS_TAGS, type OrderDetail } from "@/lib/orders";
import { paidThroughLabel } from "@/lib/payment-methods";

function formatRm(sen: number): string {
  return `RM ${(sen / 100).toFixed(2)}`;
}

/**
 * ADR-108 2026-10-04 addendum — earned profit (null: the order earned
 * nothing — not delivered, failed, refunded or unpaid) with the expected
 * figure beside it when the two differ. A loss reads in the error tone
 * (ADR-105: a manual resend can record one).
 */
function ProfitRow({ label, sen, expected }: { label: string; sen: number | null; expected?: number }) {
  const showExpected = expected !== undefined && expected !== sen;

  return (
    <div className="flex justify-between items-start">
      <dt className="text-ink-muted text-xs">{label}</dt>
      <dd className="text-right">
        <span className={`font-semibold font-mono ${sen !== null && sen < 0 ? "text-danger-ink" : sen === null ? "text-ink-muted" : "text-ink"}`}>
          {sen === null ? "—" : sen < 0 ? formatRm(sen) : `+${formatRm(sen)}`}
        </span>
        {showExpected && (
          <span className="block text-theme-xs text-ink-muted">
            {sen === null ? `Expected ${formatRm(expected)} (not earned)` : `Expected ${formatRm(expected)}`}
          </span>
        )}
      </dd>
    </div>
  );
}

export default function OrderDetailCards({ order }: { order: OrderDetail }) {
  const isMemberOrder = order.pricing_basis === "member";
  // ADR-074/075: a wallet order (Reseller API/Bot) never has a real
  // transaction fee (no CHIP round-trip) or voucher (refund-to-wallet
  // replaces it entirely, ADR-073 decision 7), and affiliate_profit is
  // always 0 by construction — showing those rows as blank/RM0.00 reads
  // as "something's missing," not "not applicable here."
  const isWalletOrder = order.pricing_basis === "reseller-wallet";
  const isAffiliateWholesale = order.pricing_basis === "affiliate";
  const isNightMarket = order.pricing_basis === "night-market";
  const basisTag = PRICING_BASIS_TAGS[order.pricing_basis] ?? { label: order.pricing_basis, severity: "secondary" as const };
  // ADR-141 decision 27: the saving as a share of the order's own frozen markup.
  const nightMarketSaving = isNightMarket && order.normal_selling_price !== null ? order.normal_selling_price - order.selling_price : null;
  const markupSen = order.standard_selling_price - order.cost_price;
  const cutOfMarkupPct = nightMarketSaving !== null && markupSen > 0 ? (nightMarketSaving / markupSen) * 100 : null;
  const dealtCutPct = order.night_market_card ? order.night_market_card.cut_permille / 10 : null;
  // ADR-108 2026-10-04 addendum: profit shown is what the ledger earned;
  // the order's own columns are the expected plan. A sandbox order never
  // reaches the ledger (ADR-018), so it shows the expected figures.
  const showExpectedOnly = order.is_test;
  const earned = order.earned_profit;
  const costBasisTags = {
    real: { label: "Real", severity: "success" as const },
    mixed: { label: "Mixed", severity: "warn" as const },
    estimated: { label: "Estimated", severity: "secondary" as const },
  };
  const costBasisTag = costBasisTags[order.cost_basis];

  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
      <div className="rounded-lg border border-border bg-surface p-6">
        <h2 className="mb-4 flex items-center gap-2 text-section-title font-semibold text-ink"><User className="h-4 w-4 text-ink-muted" />Customer Details</h2>
        {/* ADR-104 D1 fix: every <dd> here now carries an explicit
            `text-ink` color — unstyled, it silently inherited the
            browser's plain-black default (no dark-mode override exists
            for "no class at all"), which is invisible-contrast on a
            dark card. Confirmed via getComputedStyle before this fix:
            color was literally rgb(0,0,0) on a rgb(26,25,23) card. Pure
            color-token addition — no layout/label/data/function change. */}
        <dl className="space-y-2 text-sm">
          <div className="flex justify-between"><dt className="text-ink-muted">Email</dt><dd className="text-ink">{order.customer_email}</dd></div>
          <div className="flex justify-between"><dt className="text-ink-muted">Phone</dt><dd className="text-ink">{order.customer_phone ?? "—"}</dd></div>
          {/* ADR-125: a login order's player_id is its login identifier; admins see it raw. */}
          <div className="flex justify-between"><dt className="text-ink-muted">{order.customer_login ? "Login" : "Player ID"}</dt><dd className="text-ink">{order.player_id}</dd></div>
          {!order.customer_login && (
            <div className="flex justify-between"><dt className="text-ink-muted">Server/Zone ID</dt><dd className="text-ink">{order.server_id ?? "—"}</dd></div>
          )}
        </dl>
      </div>

      {/* ADR-104: "Game & fulfillment" — merges the old "Game / Package"
          card's fields under the artifact's own card boundary/heading.
          Every field is the same one that card already showed; `channel`
          is newly surfaced here but derived from `wallet_reseller`
          (already fetched, already used elsewhere on this page to tell
          a Reseller-channel order apart from a Direct one) — no new data. */}
      <div className="rounded-lg border border-border bg-surface p-6">
        <h2 className="mb-4 flex items-center gap-2 text-section-title font-semibold text-ink"><Box className="h-4 w-4 text-ink-muted" />Game & fulfillment</h2>
        {/* ADR-104 D1 fix: same explicit `text-ink` addition as Customer
            Details above — same confirmed rgb(0,0,0)-on-dark-card bug. */}
        <dl className="space-y-2 text-sm">
          <div className="flex justify-between"><dt className="text-ink-muted">Game</dt><dd className="text-ink">{order.game?.name ?? "—"}</dd></div>
          <div className="flex justify-between"><dt className="text-ink-muted">Package</dt><dd className="text-ink">{order.package?.name ?? "—"}</dd></div>
          <div className="flex justify-between">
            <dt className="text-ink-muted">Product Code (SKU)</dt>
            <dd className="font-mono text-xs font-medium text-ink">
              {order.supplier_product_ref ?? order.package?.supplier_package_ref ?? "—"}
            </dd>
          </div>
          <div className="flex justify-between"><dt className="text-ink-muted">Supplier</dt><dd className="text-ink">{order.supplier?.name ?? "—"}</dd></div>
          <div className="flex justify-between"><dt className="text-ink-muted">Channel</dt><dd className="text-ink">{order.wallet_reseller ? "Reseller" : "Direct"}</dd></div>
          <div className="flex justify-between"><dt className="text-ink-muted">Affiliate</dt><dd className="text-ink">{order.affiliate?.business_name ?? "—"}</dd></div>
          {/* ADR-074/075: only set for an order placed via the Reseller API/Bot channel — the platform's own primary affiliate above stays the storefront brand either way. */}
          {order.wallet_reseller && (
            <div className="flex justify-between"><dt className="text-ink-muted">Reseller (wallet)</dt><dd className="text-ink">{order.wallet_reseller.business_name}</dd></div>
          )}
        </dl>
      </div>

      <div className="rounded-lg border border-border bg-surface p-6">
        <div className="mb-4 flex items-center justify-between">
          <h2 className="flex items-center gap-2 text-section-title font-semibold text-ink"><TagIcon className="h-4 w-4 text-ink-muted" />Pricing Details</h2>
          <div className="flex items-center gap-1.5">
            <Tag severity={basisTag.severity}>
              {basisTag.label}
              {isMemberOrder && order.membership ? `: ${order.membership.membership_plan.name}` : ""}
            </Tag>
          </div>
        </div>
        <dl className="space-y-2.5 text-sm">
          <div className="flex justify-between items-center">
            <dt className="flex items-center gap-1 text-ink-muted">
              Cost Price
              {/* ADR-111 addendum — plain-language explainer, native
                  browser tooltip (no existing Tooltip component pattern
                  in this app yet, and a hover title is enough for a
                  short 3-line explanation). */}
              <span
                title="Real: the supplier's own price for this delivery. Mixed: a combo order where some parts are real and some are still estimated. Estimated: the catalog price — either not delivered yet, or real-cost reconciliation is off. Converted to ringgit at what our supplier deposit cost (fees and exchange spread included); orders tagged Market rate, from before November 2026, used the market mid-rate and their profit reads high."
                className="cursor-help text-ink-muted/60"
              >
                <InfoCircle className="h-3 w-3" />
              </span>
            </dt>
            <dd className="flex items-center gap-1.5 font-mono text-ink">
              {formatRm(order.effective_cost_price)}
              {/* ADR-111 addendum — 'estimated' is today's ordinary state
                  (not yet delivered, or real-cost reconciliation is off),
                  so it stays unlabeled to avoid a permanent gray badge on
                  every row; 'real'/'mixed' are the notable states worth
                  a tag. */}
              {order.cost_basis !== "estimated" && (
                <Tag severity={costBasisTag.severity}>{costBasisTag.label}</Tag>
              )}
              {/* ADR-134 decision 13: only the older basis is tagged; landed is the norm. */}
              {order.cost_rate === "market" && <Tag severity="secondary">Market rate</Tag>}
            </dd>
          </div>
          {/* Standard Selling Price is the storefront's own guest/list price — meaningless for a wallet order, which is never priced off it (the reseller's own tier markup is, shown below instead). */}
          {!isWalletOrder && (
            <div className="flex justify-between items-center">
              <dt className="text-ink-muted">Standard Selling Price</dt>
              <dd className="font-medium text-ink">{formatRm(order.standard_selling_price)}</dd>
            </div>
          )}
          {/* ADR-104 correction (re-verified live against the artifact for
              PR-2's table/detail work): purple on Orders pages is reserved
              for urgency ("need action"), not profit — that's a Reports-
              chart-specific convention (Revenue=cyan/Owner profit=purple).
              The artifact's own OrderDetailFailed mockup shows "Owner
              profit" in plain neutral text, not purple. Reverted from an
              earlier, incorrect purple-everywhere reading of decision 3. */}
          {/* ADR-108 2026-10-04 addendum: the reseller's tier markup frozen on
              the order — never re-derived from prices and costs, which drifts
              (refunds, real cost, combos). */}
          {isWalletOrder && order.wholesale_markup_pct && (
            <div className="flex justify-between items-center">
              <dt className="text-ink-muted">Reseller Markup</dt>
              <dd className="font-semibold text-ink">+{order.wholesale_markup_pct}%</dd>
            </div>
          )}
          {isAffiliateWholesale && order.wholesale_markup_pct && (
            <div className="flex justify-between items-center">
              <dt className="text-ink-muted">Wholesale Tier Markup</dt>
              <dd className="font-semibold text-ink">+{order.wholesale_markup_pct}%</dd>
            </div>
          )}
          {isMemberOrder && order.normal_selling_price !== null && (
            <div className="rounded-lg bg-info-surface p-3 space-y-1.5 text-xs">
              <div className="flex justify-between text-ink-muted">
                <span>Normal Price (Non-Member)</span>
                <span className="line-through text-ink-muted">{formatRm(order.normal_selling_price)}</span>
              </div>
              {/* ADR-027 2026-12-07 addendum, decision 5: the tier's cut of the markup, not the price saving (the row below). */}
              <div className="flex justify-between text-info-ink font-medium">
                <span>Tier discount on markup</span>
                <span>-{order.member_discount_percent}%</span>
              </div>
              <div className="flex justify-between text-info-ink font-medium">
                <span>Margin Given Up</span>
                <span>-{formatRm(order.normal_selling_price - order.selling_price)}</span>
              </div>
              {order.membership && (
                <div className="pt-1 text-theme-xs text-info-ink/80 border-t border-cyan-600/20 flex justify-between">
                  <span>Account</span>
                  <span className="truncate max-w-[200px]">{order.membership.email}</span>
                </div>
              )}
            </div>
          )}
          {isNightMarket && nightMarketSaving !== null && (
            <div className="rounded-lg bg-success-surface p-3 space-y-1.5 text-xs">
              <div className="flex justify-between text-ink-muted">
                <span>Normal Price</span>
                <span className="line-through text-ink-muted">{formatRm(order.normal_selling_price ?? 0)}</span>
              </div>
              <div className="flex justify-between text-success-ink font-medium">
                <span>Night Market Saving</span>
                <span>-{formatRm(nightMarketSaving)}</span>
              </div>
              {cutOfMarkupPct !== null && (
                <div className="flex justify-between text-success-ink font-medium">
                  <span>Cut of Markup</span>
                  <span>
                    {cutOfMarkupPct.toFixed(1)}%{dealtCutPct !== null ? ` (card ${dealtCutPct}%)` : ""}
                  </span>
                </div>
              )}
              {/* The card's cut gives way to the profit floor (1.5% of cost) when the margin is thin. */}
              {cutOfMarkupPct !== null && dealtCutPct !== null && cutOfMarkupPct < dealtCutPct - 0.5 && (
                <div className="flex justify-between text-ink-muted">
                  <span>Price set by</span>
                  <span>the profit floor</span>
                </div>
              )}
              {order.night_market_card && (
                <div className="pt-1 text-theme-xs text-success-ink/80 border-t border-border flex justify-between">
                  <span>Card</span>
                  <span>
                    #{order.night_market_card.id} · week of {order.night_market_card.week_key}
                    {order.night_market_card.is_upsize ? " · upsize" : ""}
                  </span>
                </div>
              )}
            </div>
          )}
          <div className="flex justify-between items-center">
            <dt className="text-ink-muted">Selling Price</dt>
            <dd className="font-medium text-ink">{formatRm(order.selling_price)}</dd>
          </div>
          {/* Neither ever applies to a wallet order — no voucher path (Refund to Wallet replaces it, ADR-073 decision 7) and no CHIP round-trip (debit is instant). Always 0/null there, not just usually. */}
          {!isWalletOrder && (
            <>
              {/* ADR-118 V18: already taken off Selling Price above. */}
              <div className="flex justify-between items-center">
                <dt className="text-ink-muted">Promo Discount{order.promo_code ? ` (${order.promo_code.code})` : ""}</dt>
                <dd className={order.promo_discount_sen > 0 ? "font-medium text-success-ink" : "text-ink-muted"}>
                  {order.promo_discount_sen > 0 ? `-${formatRm(order.promo_discount_sen)}` : "—"}
                </dd>
              </div>
              {order.attributed_promo_code && (
                <div className="flex justify-between items-center">
                  <dt className="text-ink-muted">Counts for KOL</dt>
                  <dd className="font-medium text-ink">
                    {order.attributed_promo_code.campaign?.name ?? "—"} ({order.attributed_promo_code.code})
                  </dd>
                </div>
              )}
              <div className="flex justify-between items-center">
                <dt className="text-ink-muted">Voucher Discount</dt>
                <dd className={order.voucher_discount ? "font-medium text-success-ink" : "text-ink-muted"}>
                  {order.voucher_discount ? `-${formatRm(order.voucher_discount)}` : "—"}
                </dd>
              </div>
              {/* A cost, not a status — neutral, not warning (that token is
                  reserved for something needing attention). */}
              <div className="flex justify-between items-center">
                <dt className="text-ink-muted">Transaction Fee</dt>
                <dd className={order.transaction_fee > 0 ? "text-neutral-ink text-xs font-mono" : "text-ink-muted"}>
                  {order.transaction_fee > 0 ? `+${formatRm(order.transaction_fee)}` : "—"}
                </dd>
              </div>
            </>
          )}

          <div className="border-t border-border pt-1.5" />

          <div className="flex justify-between items-center py-0.5">
            <dt className="font-semibold text-ink text-base">Final Amount</dt>
            <dd className="font-bold text-ink text-base font-mono">{formatRm(order.final_amount)}</dd>
          </div>

          {/* ADR-154 decision 28: a foreign order. The RM rows above are its MYR book at the day's quote; these are
              what the customer paid and what the gateway paid us for it. */}
          {order.charge && (
            <div className="rounded-md bg-neutral-surface px-2.5 py-2 space-y-1 text-theme-xs">
              <div className="flex justify-between">
                <dt className="text-ink-muted">Charged to customer ({order.region})</dt>
                <dd className="font-medium text-ink font-mono">{order.charge.final}</dd>
              </div>
              <div className="flex justify-between">
                <dt className="text-ink-muted">Selling · fee</dt>
                <dd className="text-ink font-mono">{order.charge.selling} · {order.charge.fee}</dd>
              </div>
              <div className="flex justify-between">
                <dt className="text-ink-muted">Settled by gateway</dt>
                <dd className="text-ink font-mono">{order.settlement ? formatRm(order.settlement.settled_sen) : "Not settled yet"}</dd>
              </div>
              {order.settlement && (
                <div className="flex justify-between">
                  <dt className="text-ink-muted">FX difference (not in profit)</dt>
                  <dd className="text-ink font-mono">{order.settlement.fx_sen > 0 ? "+" : ""}{formatRm(order.settlement.fx_sen)}</dd>
                </div>
              )}
            </div>
          )}

          <div className="border-t border-border pt-1.5" />

          {/* ADR-104 correction — same reasoning as the markup rows above:
              purple is Reports' profit-chart convention, not an Orders one.
              Plain neutral text here, matching the artifact's own
              OrderDetailFailed mockup ("Owner profit" in neutral ink). */}
          {/* ADR-105 decision 4/8: a manual admin resend can now record a
              genuine loss (override_reason-gated), so platform_profit is
              no longer always non-negative — the old hardcoded "+"
              prefix would have rendered "+RM -1.00" (a double sign) the
              first time that happened. A loss reads in the same error
              tone the resend guard itself uses, not the neutral tone a
              normal profit gets. */}
          {showExpectedOnly ? (
            <ProfitRow label="Platform Profit (expected)" sen={order.platform_profit} />
          ) : (
            <ProfitRow label="Platform Profit" sen={earned?.platform ?? null} expected={order.platform_profit} />
          )}
          {/* Always 0 by construction for a wallet order (no affiliate markup layered on top, ADR-073 decision 1) — Platform Profit above already carries the whole margin, so this row would only ever read as a dead zero here. */}
          {!isWalletOrder &&
            (showExpectedOnly ? (
              <ProfitRow label="Affiliate Profit (expected)" sen={order.affiliate_profit} />
            ) : (
              <ProfitRow label="Affiliate Profit" sen={earned?.affiliate ?? null} expected={order.affiliate_profit} />
            ))}
        </dl>
      </div>

      {/* ADR-104: "Payment & supplier" gains a "Fulfilment" sub-section —
          Supplier/Supplier Ref moved here (still the same two fields the
          old "Payment / Supplier" card already showed), plus a structured
          "Latest supplier result" reading the same `order.supplier_response`
          object other components already parse the same keys from
          (`error_code`/`error_message`, see NeedsReviewBanner.tsx) — no
          new data, just this card's own presentation of it instead of an
          always-open raw dump. The raw JSON itself is kept, just behind a
          native <details> disclosure instead of permanently visible. */}
      <div className="rounded-lg border border-border bg-surface p-6">
        <h2 className="mb-4 flex items-center gap-2 text-section-title font-semibold text-ink"><CreditCard className="h-4 w-4 text-ink-muted" />Payment & supplier</h2>
        {/* ADR-104 D1 fix: same explicit `text-ink` addition as the cards
            above — same confirmed rgb(0,0,0)-on-dark-card bug. */}
        <dl className="space-y-2 text-sm">
          <div className="flex justify-between"><dt className="text-ink-muted">Payment Method</dt><dd className="text-ink">{paidThroughLabel(order.payment_method, order.payment_channel_label)}</dd></div>
          <div className="flex justify-between"><dt className="text-ink-muted">Gateway</dt><dd className="text-ink">{order.payment_gateway_name ?? "—"}</dd></div>
          <div className="flex justify-between"><dt className="text-ink-muted">Payment Ref{order.payment_gateway_name ? ` (${order.payment_gateway_name})` : ""}</dt><dd className="text-ink">{order.payment_ref ?? "—"}</dd></div>
          <div className="flex justify-between"><dt className="text-ink-muted">Reference # (ORD-8)</dt><dd className="font-mono text-code-id text-ink">{order.reference_number ?? "—"}</dd></div>
        </dl>

        <p className="mb-2 mt-5 text-theme-xs font-medium uppercase tracking-wide text-ink-muted">Fulfilment</p>
        <dl className="space-y-2 text-sm">
          <div className="flex justify-between"><dt className="text-ink-muted">Supplier</dt><dd className="text-ink">{order.supplier?.name ?? "—"}</dd></div>
          <div className="flex justify-between"><dt className="text-ink-muted">Supplier Ref</dt><dd className="text-ink">{order.supplier_ref ?? "—"}</dd></div>
        </dl>

        {order.supplier_response && (() => {
          const response = order.supplier_response as Record<string, unknown>;
          const errorCode = response.error_code as string | undefined;
          const errorMessage = response.error_message as string | undefined;
          const note = response.note as string | undefined;
          const confirmedAt = response.confirmed_at as string | undefined;
          const confirmedBy = response.confirmed_failed_by as string | undefined;

          return (
            <div className="mt-4 rounded-lg border border-border bg-subtle p-3">
              <div className="flex items-center justify-between">
                <p className="text-sm font-medium text-ink">Latest supplier result</p>
                {order.delivery_status === "failed" && (
                  <span className="inline-flex items-center gap-1.5 text-sm font-medium text-danger-ink">
                    <span aria-hidden="true" className="h-1.5 w-1.5 shrink-0 rounded-full bg-current" />
                    Failed
                  </span>
                )}
              </div>
              {(errorCode || errorMessage || note || confirmedAt) && (
                <dl className="mt-2 space-y-1.5 text-sm">
                  {errorCode && <div className="flex justify-between"><dt className="text-ink-muted">Error code</dt><dd className="font-mono text-ink">{errorCode}</dd></div>}
                  {errorMessage && <div className="flex justify-between"><dt className="text-ink-muted">Message</dt><dd className="text-ink">{errorMessage}</dd></div>}
                  {note && <div className="flex justify-between"><dt className="text-ink-muted">Note</dt><dd className="text-ink">{note}</dd></div>}
                  {confirmedAt && (
                    <div className="flex justify-between">
                      <dt className="text-ink-muted">Confirmed</dt>
                      <dd className="text-ink">{new Date(confirmedAt).toLocaleString()}{confirmedBy ? ` by ${confirmedBy}` : ""}</dd>
                    </div>
                  )}
                </dl>
              )}
              <details className="mt-2">
                <summary className="cursor-pointer text-theme-xs text-ink-muted">Raw supplier response</summary>
                <pre className="mt-1 overflow-x-auto rounded-lg bg-subtle p-3 text-theme-xs text-ink-muted">
                  {JSON.stringify(order.supplier_response, null, 2)}
                </pre>
              </details>
            </div>
          );
        })()}
      </div>
    </div>
  );
}
