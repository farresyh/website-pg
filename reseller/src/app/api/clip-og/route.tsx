import { readFile } from "node:fs/promises";
import { join } from "node:path";
import { ImageResponse } from "next/og";
import { dictionary, fill, isLocale } from "@/lib/clip/i18n";
import { ruleVars } from "@/lib/clip/rules";
import { clipStatus } from "@/lib/clip/server-status";

/**
 * ADR-148 SEO/GEO addendum G6: the share card (1200×630) for a public page, in its language,
 * drawn from one template on the PekanClip design (F1 palette, Space Grotesk/Inter, the mascot),
 * with the rate range from the panel, so the card never states a stale figure. `next/og` reads
 * neither woff2 nor webp, so `lib/clip/og/` holds static TTF instances of the synced fonts (made
 * once with fontTools: `instantiateVariableFont(wght=700|500)`) and a PNG of the brand-kit mascot.
 */
export const runtime = "nodejs";

const ASSETS = join(process.cwd(), "src/lib/clip/og");
// The F1 palette (clip-theme.generated.css): next/og cannot read CSS variables.
const INK = "#19192f";
const PAGE = "#f7f4ec";
const PRIMARY = "#6b38d4";
const CYAN = "#57dffe";
const TEAL = "#00687a";
const MUTED = "#4b4550";

export async function GET(request: Request): Promise<Response> {
  const lang = new URL(request.url).searchParams.get("lang");
  const locale = isLocale(lang) ? lang : "ms";
  const { meta } = dictionary(locale);
  const [status, display, body, mascot] = await Promise.all([
    clipStatus(),
    readFile(join(ASSETS, "space-grotesk-700.ttf")),
    readFile(join(ASSETS, "inter-500.ttf")),
    readFile(join(ASSETS, "mascot-come-here.png")),
  ]);
  const rate = status ? fill(meta.ogRate, ruleVars(status.rules)) : null;

  return new ImageResponse(
    (
      <div style={{ width: "100%", height: "100%", display: "flex", background: PAGE, fontFamily: "Inter", color: INK }}>
        <div style={{ display: "flex", flexDirection: "column", justifyContent: "space-between", padding: "64px 56px 56px 72px", width: 820 }}>
          <div style={{ display: "flex", alignItems: "center", gap: 16 }}>
            <div style={{ display: "flex", alignItems: "center", justifyContent: "center", width: 64, height: 64, borderRadius: 10, border: `4px solid ${INK}`, background: PRIMARY, color: "#ffffff", fontFamily: "Space Grotesk", fontSize: 26 }}>PC</div>
            <div style={{ display: "flex", fontFamily: "Space Grotesk", fontSize: 44, letterSpacing: -1 }}>
              <span>Pekan</span>
              <span style={{ color: TEAL }}>Clip</span>
            </div>
          </div>
          <div style={{ display: "flex", flexDirection: "column", gap: 24 }}>
            <div style={{ fontFamily: "Space Grotesk", fontSize: 58, lineHeight: 1.06, letterSpacing: -1.5 }}>{meta.ogTitle}</div>
            {rate && (
              <div style={{ display: "flex" }}>
                <div style={{ display: "flex", background: INK, color: CYAN, padding: "12px 20px", borderRadius: 8, fontSize: 32 }}>{rate}</div>
              </div>
            )}
          </div>
          <div style={{ display: "flex", flexDirection: "column", gap: 6, fontSize: 24, color: MUTED }}>
            <span>{meta.ogFooter}</span>
            <span style={{ color: INK, fontFamily: "Space Grotesk" }}>clippers.pekangame.com</span>
          </div>
        </div>
        <div style={{ display: "flex", flex: 1, background: PRIMARY, alignItems: "flex-end", justifyContent: "center", borderLeft: `6px solid ${INK}` }}>
          {/* eslint-disable-next-line @next/next/no-img-element -- next/og draws a plain img */}
          <img src={`data:image/png;base64,${mascot.toString("base64")}`} height={440} alt="" />
        </div>
      </div>
    ),
    {
      width: 1200,
      height: 630,
      fonts: [
        { name: "Space Grotesk", data: display, weight: 700, style: "normal" },
        { name: "Inter", data: body, weight: 500, style: "normal" },
      ],
      headers: { "Cache-Control": "public, s-maxage=300, stale-while-revalidate=86400" },
    },
  );
}
