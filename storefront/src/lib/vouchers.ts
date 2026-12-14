import { phoneFields, type Phone } from "./phone";
import type { JokiSelection } from "@/lib/joki";
import { z } from "zod";
import { apiFetch } from "@/lib/api-client";
import { parseResponse } from "@/lib/schema-validation";

/**
 * ADR-024 decision #1's "Apply" button — read-only preview, never
 * locks or spends a voucher's remaining balance (that only ever
 * happens later, inside the real POST /api/checkout submission — see
 * lib/checkout.ts's CheckoutPayload.voucher_code). Money is still
 * server-computed here (ORD-9): gameId/packageId, not a price, is
 * what's sent — VoucherPreviewController recomputes the real selling
 * price from the stored Package itself.
 *
 * ADR-044: schema is the source of truth for the response shape below.
 */

const VoucherMoneySchema = z.object({ minor: z.number(), currency: z.string(), display: z.string() });

/** ADR-154 2026-12-14 4c addendum: in the currency charged (item 226: the old ringgit keys are not read). */
const VoucherPreviewResultSchema = z.object({
  selling_price_money: VoucherMoneySchema,
  discount_money: VoucherMoneySchema,
  remaining_after_money: VoucherMoneySchema.nullable(),
});

export type VoucherPreviewResult = z.infer<typeof VoucherPreviewResultSchema>;

export async function previewVoucher(
  gameId: number,
  packageId: number,
  voucherCode: string,
  customerEmail: string,
  customerPhone?: Phone,
  /** ADR-126: the climb, so a joki voucher is previewed against the price checkout charges. */
  joki?: JokiSelection,
  /** ADR-118 V7: the voucher is capped at the price after the promo. */
  promo?: { code: string; playerId: string; serverId?: string },
) {
  const path = "/api/vouchers/preview";
  const raw = await apiFetch<unknown>(path, {
    method: "POST",
    body: {
      game_id: gameId,
      package_id: packageId,
      voucher_code: voucherCode,
      customer_email: customerEmail,
      ...(customerPhone && customerPhone.number !== "" ? phoneFields(customerPhone) : {}),
      joki,
      promo_code: promo?.code,
      player_id: promo?.playerId,
      server_id: promo?.serverId || undefined,
    },
  });
  return parseResponse(VoucherPreviewResultSchema, raw, "VoucherPreviewResult", path);
}
