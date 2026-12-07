import { readFile } from "node:fs/promises";
import { join } from "node:path";
import { ImageResponse } from "next/og";
import { dictionary, isLocale } from "@/lib/clip/i18n";

/**
 * ADR-148 SEO/GEO addendum G6: the share card (1200×630) for a public page, in its language. The
 * layout is the founder's logo kit v1.0 `og/pekanclip-og-default` (2026-12-07), drawn here so each
 * language gets its own text; the kit's PNG is Malay only. It states no rate, so nothing on it goes
 * stale. `next/og` reads no woff2, so `lib/clip/og/` holds static TTF instances of the synced fonts
 * (made once with fontTools: `instantiateVariableFont(wght=…)`).
 */
export const runtime = "nodejs";

const ASSETS = join(process.cwd(), "src/lib/clip/og");
const LOGO = join(process.cwd(), "public/images/clip/pekanclip-horizontal.svg");
// The kit palette: next/og cannot read CSS variables.
const INK = "#19192f";
const PAPER = "#f7f4ec";
const VIOLET = "#6b38d4";
const CYAN = "#57dffe";
const MUTED = "#4b4550";

const BRACKETS = [
  { top: 40, left: 40, borderTop: 1, borderLeft: 1 },
  { top: 40, right: 40, borderTop: 1, borderRight: 1 },
  { bottom: 40, left: 40, borderBottom: 1, borderLeft: 1 },
  { bottom: 40, right: 40, borderBottom: 1, borderRight: 1 },
].map(({ borderTop, borderRight, borderBottom, borderLeft, ...at }) => {
  const side = (on?: number) => (on ? `12px solid ${VIOLET}` : "none");
  return { ...at, borderTop: side(borderTop), borderRight: side(borderRight), borderBottom: side(borderBottom), borderLeft: side(borderLeft) };
});

export async function GET(request: Request): Promise<Response> {
  const lang = new URL(request.url).searchParams.get("lang");
  const { meta } = dictionary(isLocale(lang) ? lang : "ms");
  const [display, body, mono, logo] = await Promise.all([
    readFile(join(ASSETS, "space-grotesk-700.ttf")),
    readFile(join(ASSETS, "inter-500.ttf")),
    readFile(join(ASSETS, "jetbrains-mono-700.ttf")),
    readFile(LOGO),
  ]);
  // next/og lays text out as flex items, so the headline is one item per word: it wraps like text
  // and the accent words ("Dibayar") take the violet.
  const accent = new Set(meta.ogAccent.split(" "));

  return new ImageResponse(
    (
      <div style={{ width: "100%", height: "100%", display: "flex", flexDirection: "column", alignItems: "center", background: PAPER, border: `6px solid ${INK}`, fontFamily: "Inter", color: INK, position: "relative" }}>
        {BRACKETS.map((style, i) => (
          <div key={i} style={{ position: "absolute", width: 56, height: 56, ...style }} />
        ))}
        {/* eslint-disable-next-line @next/next/no-img-element -- next/og draws a plain img */}
        <img src={`data:image/svg+xml;base64,${logo.toString("base64")}`} height={112} width={355} alt="" style={{ marginTop: 44 }} />
        <div style={{ marginTop: 22, fontFamily: "JetBrains Mono", fontSize: 16, letterSpacing: 1.5, color: VIOLET, textTransform: "uppercase" }}>{meta.ogKicker}</div>
        <div style={{ display: "flex", flexWrap: "wrap", justifyContent: "center", columnGap: 16, width: 560, marginTop: 14, fontFamily: "Space Grotesk", fontSize: 60, lineHeight: 1.06, letterSpacing: -1 }}>
          {meta.ogTitle.split(" ").map((word, i) => (
            <span key={i} style={{ color: accent.has(word) ? VIOLET : INK }}>{word}</span>
          ))}
        </div>
        <div style={{ display: "flex", textAlign: "center", width: 580, marginTop: 20, fontSize: 21, lineHeight: 1.4, color: MUTED }}>{meta.ogLine}</div>
        <div style={{ display: "flex", position: "absolute", bottom: 46, background: INK, color: CYAN, padding: "10px 22px", borderRadius: 6, fontFamily: "JetBrains Mono", fontSize: 19 }}>clippers.pekangame.com</div>
      </div>
    ),
    {
      width: 1200,
      height: 630,
      fonts: [
        { name: "Space Grotesk", data: display, weight: 700, style: "normal" },
        { name: "Inter", data: body, weight: 500, style: "normal" },
        { name: "JetBrains Mono", data: mono, weight: 700, style: "normal" },
      ],
      headers: { "Cache-Control": "public, s-maxage=300, stale-while-revalidate=86400" },
    },
  );
}
