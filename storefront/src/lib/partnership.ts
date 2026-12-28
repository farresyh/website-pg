import { z } from "zod";
import { apiFetch } from "@/lib/api-client";
import { parseResponse } from "@/lib/schema-validation";
import { catalogCache, safeRead } from "@/lib/cache";
import type { ResellerPriceListPackage, ResellerPriceListTier } from "@/lib/reseller-price-list";

/**
 * ADR-133 2026-12-28 addendum: the facts on `/partnership`, each read by the
 * backend from where sign-up itself reads it (the tiers offered and their first
 * payment, the documents asked for, whether sign-ups are open). The page adds
 * words, never a number.
 */
const PartnershipWireSchema = z.object({
  tiers: z.array(z.object({ id: z.number(), name: z.string(), first_topup_sen: z.number() })),
  samples: z.object({
    game: z.string().nullable(),
    packages: z.array(z.object({ name: z.string(), prices: z.array(z.object({ tier_id: z.number(), price_sen: z.number() })) })),
  }),
  documents: z.object({ individual: z.array(z.string()), company: z.array(z.string()) }),
  // Null while sign-ups are closed.
  apply_url: z.string().nullable(),
  login_url: z.string(),
});

const OffWireSchema = z.object({ tiers: z.array(z.unknown()).length(0) });

export interface PartnershipTier extends ResellerPriceListTier {
  firstTopupSen: number;
}

export interface Partnership {
  tiers: PartnershipTier[];
  sampleGame: string | null;
  samples: ResellerPriceListPackage[];
  documents: { individual: string[]; company: string[] };
  applyUrl: string | null;
  loginUrl: string;
}

const PATH = "/api/catalog/partnership";

/** Null when the page is off (another brand, another region, or no tier offered) or cannot be read. */
export async function getPartnership(): Promise<Partnership | null> {
  return safeRead<Partnership | null>(
    "getPartnership",
    async () => {
      const raw = await apiFetch<unknown>(PATH, { next: catalogCache });
      if (OffWireSchema.safeParse(raw).success) return null;
      const wire = parseResponse(PartnershipWireSchema, raw, "PartnershipWire", PATH);

      return {
        tiers: wire.tiers.map((tier) => ({ id: tier.id, name: tier.name, firstTopupSen: tier.first_topup_sen })),
        sampleGame: wire.samples.game,
        samples: wire.samples.packages.map((pkg) => ({
          name: pkg.name,
          pricesRmByTierId: Object.fromEntries(pkg.prices.map((p) => [p.tier_id, p.price_sen / 100])),
        })),
        documents: wire.documents,
        applyUrl: wire.apply_url,
        loginUrl: wire.login_url,
      };
    },
    null,
  );
}
