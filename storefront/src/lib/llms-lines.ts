
/**
 * ADR-043 + ADR-140 decision 10: one game's line in /llms.txt. A published
 * summary rides on the end of it. The summary is collapsed to one line, so
 * admin text can never start a new line, heading or link in the file.
 * Dependency-free: the price arrives already written by the API.
 */
export interface GameLineInput {
  origin: string;
  name: string;
  slug: string;
  category: string;
  /** The cheapest price, already written ("RM5.00"). */
  priceFrom: string | null;
  summary: string | null;
}

export function gameLine({ origin, name, slug, category, priceFrom, summary }: GameLineInput): string {
  const price = priceFrom !== null ? ` - from ${priceFrom}` : "";
  const categoryPart = category ? ` (${category})` : "";
  const oneLine = summary?.replace(/\s+/g, " ").trim();
  return `- [${name}](${origin}/order/${slug})${categoryPart}${price}${oneLine ? `: ${oneLine}` : ""}`;
}

/**
 * ADR-140 2026-12-17 addendum (2), decision 4: the whole of /llms.txt, one
 * section per region the brand sells in (the sitemap's loop), with that
 * region's prefixed URLs, currency and content. The facts block and the legal
 * pages are the primary brand's only (`company`, `legalPages`), which never names
 * another brand's operator.
 */
export interface LlmsRegion {
  /** "Malaysia", "Singapore", "the Philippines". */
  label: string;
  /** "", "/sg". */
  prefix: string;
  currency: string;
  games: Omit<GameLineInput, "origin">[];
  checkId: { name: string; slug: string }[];
}

export interface LlmsInput {
  origin: string;
  storeName: string;
  summary: string;
  regions: LlmsRegion[];
  company: { name: string; regNo: string | null; address: string | null } | null;
  /** The legal pages name the operating company: listed on the primary brand only (as in the sitemap). */
  legalPages: boolean;
  /** PekanClip's address, on the primary brand once it has launched (ADR-148 G8, E6). */
  pekanClipUrl: string | null;
  deliveryEstimate: string | null;
  supportEmail: string | null;
  supportPhone: string | null;
}

const oneLine = (text: string) => text.replace(/\s+/g, " ").trim();

export function buildLlmsTxt({ origin, storeName, summary, regions, company, legalPages, pekanClipUrl, deliveryEstimate, supportEmail, supportPhone }: LlmsInput): string {
  const lines: string[] = [`# ${oneLine(storeName)}`, "", `> ${oneLine(summary)}`, ""];

  if (company) {
    lines.push("## About");
    lines.push(`- Operated by ${oneLine(company.name)}${company.regNo ? ` (${oneLine(company.regNo)})` : ""}, Malaysia`);
    lines.push(`- Sells in: ${regions.map((r) => `${r.label.replace(/^the /, "")} (${r.currency})`).join(", ")}`);
    lines.push("- No account needed: enter the game ID, pay, and the top-up is delivered automatically");
    if (deliveryEstimate) lines.push(`- ${oneLine(deliveryEstimate)}; each game page shows its own delivery time`);
    lines.push(`- A failed order is refunded as store credit: [Refund Policy](${origin}/refund-policy)`);
    if (supportEmail) lines.push(`- Support email: ${oneLine(supportEmail)}`);
    if (supportPhone) lines.push(`- Support WhatsApp: +${supportPhone.replace(/\D/g, "")}`);
    lines.push("");
  }

  for (const region of regions) {
    const base = origin + region.prefix;
    const heading = regions.length > 1 ? ` (${region.label.replace(/^the /, "")}, ${region.currency})` : "";
    if (region.games.length > 0) {
      lines.push(`## Games${heading}`);
      for (const game of region.games) lines.push(gameLine({ ...game, origin: base }));
      lines.push("");
    }
    if (region.checkId.length > 0) {
      lines.push(`## Game ID Checker${heading}`);
      lines.push(`- [Game ID Checker](${base}/check-id): free lookup of a game account's nickname and the store that tops it up`);
      for (const family of region.checkId) lines.push(`- [${oneLine(family.name)} ID Checker](${base}/check-id/${family.slug})`);
      lines.push("");
    }
  }

  lines.push("## Pages");
  lines.push(`- [Track Order](${origin}/track-order): check the delivery status of a past order`);
  if (legalPages) {
    lines.push(`- [About Us](${origin}/about-us)`);
    lines.push(`- [Terms & Conditions](${origin}/terms)`);
    lines.push(`- [Refund Policy](${origin}/refund-policy)`);
    lines.push(`- [Privacy Policy](${origin}/privacy)`);
  }
  if (pekanClipUrl) lines.push(`- [PekanClip](${pekanClipUrl}): ${oneLine(storeName)}'s clipping site, where clippers in Malaysia and Indonesia are paid to edit its creators' videos`);

  return lines.join("\n") + "\n";
}
