import { NextResponse } from "next/server";
import { cookies } from "next/headers";
import { CLIP_SESSION_COOKIE } from "@/lib/clip/session";

/**
 * ADR-148 PR 7 (M5–M7): the Google sign-in's last step, mirroring `clip-login`. `exchange` trades
 * the callback's one-time code (with the tab's nonce); `register` finishes a Google sign-up. When
 * Laravel returns a session, the presence-only cookie is set; it never holds the token.
 */
const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://backend.test";

export async function POST(request: Request) {
  const body = await request.json().catch(() => null);
  const action = body?.action;
  if (action !== "exchange" && action !== "register") {
    return NextResponse.json({ message: "Unknown action." }, { status: 422 });
  }

  const rest: Record<string, unknown> = { ...body };
  delete rest.action;
  const laravel = await fetch(`${API_BASE_URL}/api/clipper/${action === "exchange" ? "oauth/google/exchange" : "register"}`, {
    method: "POST",
    headers: { Accept: "application/json", "Content-Type": "application/json" },
    body: JSON.stringify(rest),
  });
  const payload = await laravel.json().catch(() => null);

  if (laravel.ok && typeof payload?.token === "string") {
    (await cookies()).set(CLIP_SESSION_COOKIE, "1", {
      httpOnly: true,
      sameSite: "lax",
      secure: process.env.NODE_ENV === "production",
      path: "/",
    });
  }

  return NextResponse.json(payload ?? { message: "Sign-in failed." }, { status: laravel.status });
}
