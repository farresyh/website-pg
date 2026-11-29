import { test } from "node:test";
import assert from "node:assert/strict";
import { buildTrackingContext } from "./context.ts";

// ADR-151 decision 12 (S4): the browser reads the vendor cookies and sends
// only values the backend's TrackingContextRules accept.

test("reads GA client and session IDs, Meta and TikTok cookies, and the path", () => {
  const cookie = "_ga=GA1.1.1234567890.1732860000; _ga_ABC123=GS1.1.1732869999.4.1.1732870100.0.0.0; _fbp=fb.1.1732860000000.987654321; _fbc=fb.1.1732860000000.IwAR0abc_DEF-1; _ttp=2abcXYZ_ttp.1; other=x";
  assert.deepEqual(buildTrackingContext(cookie, "/order/mlbb-my", "E.C.P.abc123"), {
    ga_client_id: "1234567890.1732860000",
    ga_session_id: "1732869999",
    fbp: "fb.1.1732860000000.987654321",
    fbc: "fb.1.1732860000000.IwAR0abc_DEF-1",
    ttp: "2abcXYZ_ttp.1",
    ttclid: "E.C.P.abc123",
    page_path: "/order/mlbb-my",
  });
});

test("reads the newer GS2 session cookie", () => {
  assert.equal(buildTrackingContext("_ga_XYZ=GS2.1.s1732869999$o5$g1$t1732870100$j60$l0$h0", "/", null).ga_session_id, "1732869999");
});

test("no cookies: only the path", () => {
  assert.deepEqual(buildTrackingContext("", "/order/mlbb-my", null), { page_path: "/order/mlbb-my" });
});

test("a value the backend would refuse is dropped, never sent", () => {
  const ctx = buildTrackingContext("_ga=GA1.1.abc.def; _fbp=<script>; _ttp=%E0%A4%A", "/a path", "bad value!");
  assert.deepEqual(ctx, {});
});
