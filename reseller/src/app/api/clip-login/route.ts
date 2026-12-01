import { NextResponse } from "next/server";
import { cookies } from "next/headers";
import { CLIP_SESSION_COOKIE } from "@/lib/clip/session";

/**
 * ADR-148 (PekanClip): the clipper sign-in, mirroring `app/api/login` for the portal. The token
 * and profile go back as JSON (the browser calls Laravel directly, ADR-009); the presence-only
 * cookie lets `proxy.ts` gate the signed-in pages. It never holds the token.
 */
const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://backend.test";

export async function POST(request: Request) {
  const body = await request.json().catch(() => null);
  if (!body?.email || !body?.password) {
    return NextResponse.json({ message: "Email and password are required." }, { status: 422 });
  }

  const laravel = await fetch(`${API_BASE_URL}/api/clipper/login`, {
    method: "POST",
    headers: { Accept: "application/json", "Content-Type": "application/json" },
    body: JSON.stringify({ email: body.email, password: body.password }),
  });
  const payload = await laravel.json().catch(() => null);

  if (!laravel.ok) {
    return NextResponse.json({ message: payload?.message ?? "Sign-in failed.", errors: payload?.errors }, { status: laravel.status });
  }

  (await cookies()).set(CLIP_SESSION_COOKIE, "1", {
    httpOnly: true,
    sameSite: "lax",
    secure: process.env.NODE_ENV === "production",
    path: "/",
  });

  return NextResponse.json(payload);
}
