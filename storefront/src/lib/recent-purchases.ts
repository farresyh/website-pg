import { z } from "zod";
import { apiFetch } from "@/lib/api-client";
import { parseResponse } from "@/lib/schema-validation";
import { safeRead, scheduledCatalogCache } from "@/lib/cache";

/**
 * ADR-141 decision 34 (2026-11-27 addendum): the home page's recent-purchases
 * ticker. GET /api/catalog/recent-purchases gives this brand's latest real
 * Delivered orders (game, package, when), or [] when the Settings → Platform
 * switch is off or the brand has none, and the ticker then renders nothing.
 * The 60 s cache matches the backend's: it moves with time, not with a save.
 */
const RecentPurchaseWireSchema = z.object({
  game_name: z.string(),
  package_name: z.string(),
  delivered_at: z.string(),
});

export type RecentPurchase = z.infer<typeof RecentPurchaseWireSchema>;

export async function listRecentPurchases(): Promise<RecentPurchase[]> {
  const path = "/api/catalog/recent-purchases";
  return safeRead(
    "listRecentPurchases",
    async () => {
      const raw = await apiFetch<unknown>(path, { next: scheduledCatalogCache });
      return parseResponse(z.array(RecentPurchaseWireSchema), raw, "RecentPurchase[]", path);
    },
    [],
  );
}
