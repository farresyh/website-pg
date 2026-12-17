import { z } from "zod";
import { CURRENCIES, type Currency } from "@/lib/money";
import { apiFetch } from "@/lib/api-client";
import { parseResponse } from "@/lib/schema-validation";
import { catalogCache, safeRead } from "@/lib/cache";

/**
 * Real request/response contract for the public payment-methods
 * endpoint (PaymentMethodCatalogController, ADR-022's newest addendum
 * decision 5) — replaces placeholder-data.ts's hardcoded
 * PLACEHOLDER_PAYMENT_CHANNELS, which was never actually live for
 * either gateway (admin activate/deactivate in /middleware/payment-
 * methods had zero effect on what this page showed). Deliberately has
 * no `gateway` field — which processor handles a channel is an
 * internal routing detail the backend never serializes here. The
 * backend names each group (`categoryLabel`, in display order) and the
 * method (`methodKey`, for its mark), and gives its minimum order
 * (ADR-022 2026-12-11 PayLater addendum, decisions 9–11).
 *
 * ADR-044: schema is the source of truth for the wire shape below.
 */
export interface PaymentChannel {
  channelCode: string;
  label: string;
  category: string;
  categoryLabel: string;
  methodKey: string | null;
  /** The least fee base (price after every discount, before the fee) this method takes, in `currency`; 0 = none. */
  minOrderMinor: number;
  currency: Currency;
}

const PaymentChannelWireSchema = z.object({
  channel_code: z.string(),
  label: z.string(),
  category: z.string(),
  category_label: z.string(),
  method_key: z.string().nullable(),
  min_order_minor: z.number().int().nonnegative(),
  currency: z.enum(CURRENCIES),
});

/** ADR-022 2026-12-04 addendum, decision 14: where the list is shown. */
export type PaymentSurface = "storefront" | "membership";

export async function listPaymentChannels(surface: PaymentSurface = "storefront"): Promise<PaymentChannel[]> {
  const path = `/api/catalog/payment-methods?surface=${surface}`;
  return safeRead(
    "listPaymentChannels",
    async () => {
      const raw = await apiFetch<unknown>(path, { next: catalogCache });
      const wire = parseResponse(z.array(PaymentChannelWireSchema), raw, "PaymentChannelWire[]", path);
      return wire.map((channel) => ({
        channelCode: channel.channel_code,
        label: channel.label,
        category: channel.category,
        categoryLabel: channel.category_label,
        methodKey: channel.method_key,
        minOrderMinor: channel.min_order_minor,
        currency: channel.currency,
      }));
    },
    [],
  );
}
