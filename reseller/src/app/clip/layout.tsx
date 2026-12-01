import type { Metadata } from "next";
import { ClipLocaleProvider } from "@/components/clip/ClipLocale";
import ClipShell from "@/components/clip/ClipShell";
import { serverLocale } from "@/lib/clip/server-locale";

/**
 * ADR-148 (PekanClip): served only on the `clippers.` host, where `proxy.ts` rewrites `/x` to
 * `/clip/x`; the portal and onboarding hosts 404 `/clip`. Not indexed until sign-ups open.
 */
export const metadata: Metadata = {
  title: "PekanClip",
  description: "Clip PekanGame creator campaigns on TikTok and YouTube Shorts and get paid per 1,000 views.",
  robots: { index: false, follow: false },
};

export default async function ClipLayout({ children }: { children: React.ReactNode }) {
  const locale = await serverLocale();

  return (
    <ClipLocaleProvider locale={locale}>
      <ClipShell>{children}</ClipShell>
    </ClipLocaleProvider>
  );
}
