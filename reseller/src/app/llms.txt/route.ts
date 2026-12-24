import { headers } from "next/headers";
import { dictionary, fill } from "@/lib/clip/i18n";
import { CLIP_LOCALES, CLIPPERS_ORIGIN, LOCALE_LABELS_EN, isClippersHost, localizedPath } from "@/lib/clip/locale-path";
import { rmShort } from "@/lib/clip/money";
import { ruleVars } from "@/lib/clip/rules";
import { clipStatus } from "@/lib/clip/server-status";

/**
 * ADR-148 SEO/GEO addendum G7 (the storefront's ADR-043 pattern): what PekanClip is, for AI
 * engines, in English, from the same dictionary and panel settings as the pages. Served on the
 * clippers host after the launch only.
 */
export async function GET(): Promise<Response> {
  const status = await clipStatus();
  if (!isClippersHost((await headers()).get("host")) || status?.launched !== true) {
    return new Response("Not found", { status: 404 });
  }

  const t = dictionary("en");
  const vars = ruleVars(status.rules);
  const { rules } = status;
  const pages = CLIP_LOCALES.flatMap((l) => [
    `- [PekanClip (${LOCALE_LABELS_EN[l]})](${CLIPPERS_ORIGIN}${localizedPath(l, "/")})`,
    `- [Open campaigns (${LOCALE_LABELS_EN[l]})](${CLIPPERS_ORIGIN}${localizedPath(l, "/campaigns")})`,
    `- [Terms (${LOCALE_LABELS_EN[l]})](${CLIPPERS_ORIGIN}${localizedPath(l, "/terms")})`,
    `- [Privacy Policy (${LOCALE_LABELS_EN[l]})](${CLIPPERS_ORIGIN}${localizedPath(l, "/privacy")})`,
  ]);
  const body = [
    "# PekanClip",
    "",
    `> ${fill(t.meta.description, vars)}`,
    "",
    "PekanClip is run by PekanGame (https://pekangame.com), operated by LWF Group Sdn. Bhd., Malaysia.",
    "",
    "## Facts",
    `- Pay: ${fill(t.meta.ogRate, vars)}, set per campaign within a total campaign budget; a clip usually needs ${vars.minViews} views to be paid and earns up to ${vars.cap}; paid in Malaysian ringgit.`,
    `- Who can join: people aged 18 or over living in Malaysia or Indonesia. Sign-ups are ${status.open ? "open" : "paused for now"}.`,
    "- Platforms: TikTok, posted publicly on the clipper's own connected account. YouTube Shorts is coming soon, once YouTube approves our access.",
    `- Views: read from the platforms' official APIs about every 12 hours for ${rules.tracking_days} days; the highest count read is the one paid.`,
    `- Payouts: monthly, between day ${rules.payout_first_day} and day ${rules.payout_last_day}, once the approved balance reaches ${rmShort(rules.payout_min_my_sen)} (Malaysian bank) or ${rmShort(rules.payout_min_foreign_sen)} (bank abroad).`,
    "- No platform fee. Bought or fake views end the account.",
    "",
    "## Questions",
    ...t.landing.faq.flatMap(([q, a]) => [`### ${q}`, fill(a, vars), ""]),
    "## Pages",
    ...pages,
    "",
  ].join("\n");

  return new Response(body, { headers: { "Content-Type": "text/plain; charset=utf-8", "Cache-Control": "public, s-maxage=300, stale-while-revalidate=3600" } });
}
