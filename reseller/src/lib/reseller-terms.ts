import { formatRm } from "@/lib/format";

/**
 * ADR-133 2026-12-23 addendum, decision 12: the reseller terms, one text. Accepted at the
 * self-serve pay step and shown on the Purchase Balance page. "Your first payment" and
 * "Pay within 7 days" are the two clauses the self-serve sign-up added; the founder approves
 * any change to this wording.
 */
export interface Term {
  title: string;
  body: string;
}

export function resellerTerms(limits?: { max_topup_sen: number; balance_cap_sen: number } | null): Term[] {
  return [
    { title: "Only for PekanGame", body: "The balance can only be used to buy on PekanGame. It cannot be withdrawn, cashed out or transferred to anyone." },
    {
      title: "Limits",
      body: limits
        ? `Up to ${formatRm(limits.max_topup_sen)} per payment, and a balance of up to ${formatRm(limits.balance_cap_sen)}. Payments above these are not accepted.`
        : "Limits apply to each payment and to your total balance.",
    },
    {
      title: "Your first payment",
      body: "The payment that opens your account is Purchase Balance, not a fee: all of it is yours to spend on orders. It is refunded only if your account is closed.",
    },
    {
      title: "Pay within 7 days",
      body: "An account whose first payment is not made within 7 days of choosing a tier is deactivated. If it stays unpaid for 30 days after that, it is closed.",
    },
    { title: "Failed orders", body: "If an order cannot be delivered, the amount is returned to your Purchase Balance." },
    { title: "Closing your account", body: "If your account is closed, any unused balance is refunded to the original payer." },
  ];
}
