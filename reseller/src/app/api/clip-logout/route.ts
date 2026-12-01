import { NextResponse } from "next/server";
import { cookies } from "next/headers";
import { CLIP_SESSION_COOKIE } from "@/lib/clip/session";

/** ADR-148 (PekanClip): revokes the token at Laravel when there is one, and always clears the cookie. */
const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://backend.test";

export async function POST(request: Request) {
  const authHeader = request.headers.get("Authorization");
  if (authHeader) {
    await fetch(`${API_BASE_URL}/api/clipper/logout`, {
      method: "POST",
      headers: { Accept: "application/json", Authorization: authHeader },
    }).catch(() => null);
  }

  (await cookies()).delete(CLIP_SESSION_COOKIE);

  return NextResponse.json({ message: "Logged out" });
}
