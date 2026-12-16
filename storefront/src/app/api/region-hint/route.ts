/**
 * ADR-154 PR 7 addendum, point 17: the visitor's country for the region
 * suggestion, read after mount so no page renders per visitor. Vercel's
 * geo header only; nothing stored, nothing logged.
 */
export function GET(request: Request) {
  return Response.json(
    { country: request.headers.get("x-vercel-ip-country") },
    { headers: { "Cache-Control": "private, no-store" } },
  );
}
