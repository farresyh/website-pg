import { NextResponse } from "next/server";
import { cookies } from "next/headers";
import { CLIP_SESSION_COOKIE, CLIP_SESSION_DAYS } from "@/lib/clip/session";

/**
 * ADR-148 (PekanClip): sets the presence-only cookie behind `proxy.ts`'s redirect gate, after the
 * browser has signed in against Laravel directly (password or Google; `lib/clip/api.ts`). It never
 * sees or holds the token, and it is not a security boundary: every clipper page's data comes
 * from Laravel with the bearer token. Security review 2026-12-06: Laravel used to be called from
 * here, so it saw Vercel's IP and every clipper shared one login rate limit.
 */
export async function POST() {
  (await cookies()).set(CLIP_SESSION_COOKIE, "1", {
    httpOnly: true,
    sameSite: "lax",
    secure: process.env.NODE_ENV === "production",
    path: "/",
    maxAge: CLIP_SESSION_DAYS * 86_400,
  });

  return NextResponse.json({ ok: true });
}
