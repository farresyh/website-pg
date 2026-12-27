import { NextResponse } from "next/server";
import { cookies } from "next/headers";
import { SESSION_COOKIE_NAME } from "@/lib/auth";

/**
 * ADR-058 58a: sets the presence-only cookie behind `proxy.ts`'s redirect gate, after the browser
 * has signed in against Laravel's POST /api/affiliate/login directly (the login page). Mirrors
 * `admin/src/app/api/login/route.ts` (ADR-121). It never holds the token and is not a security
 * boundary. Security review 2026-12-06: Laravel used to be called from here, so it saw Vercel's
 * IP and every partner shared one login rate limit.
 */
export async function POST() {
  const cookieStore = await cookies();
  cookieStore.set(SESSION_COOKIE_NAME, "1", {
    httpOnly: true,
    sameSite: "lax",
    secure: process.env.NODE_ENV === "production",
    path: "/",
    // As long as the longest sign-in (ADR-159); a sign-in that ended sooner is caught by the first 401.
    maxAge: 30 * 86_400,
  });

  return NextResponse.json({ ok: true });
}
