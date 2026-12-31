/**
 * ADR-148 2026-12-31 addendum: what a search engine gets from PekanClip's public pages, on the real
 * `next build` output against a stub API. A unit test cannot see this: the bug it guards against (a
 * closed campaign that stayed "open" and indexed for a week) lived in Next's Data Cache.
 *
 * Run by `npm run test:pages`, after `NEXT_PUBLIC_API_URL=http://127.0.0.1:4010 npm run build`.
 */
import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { rmSync } from "node:fs";
import http from "node:http";
import { after, before, test } from "node:test";

const API_PORT = 4010;
const SITE_PORT = 3912;

const card = (id) => ({
  id,
  title: `Campaign ${id}`,
  kol_name: "Creator",
  cover_image_url: null,
  hashtags: ["#PekanGame"],
  platforms: ["tiktok"],
  rate_per_1k_sen: 100,
  min_views: 5000,
  max_per_clip_sen: 10000,
  budget_sen: 100000,
  budget_left_sen: 100000,
  budget_used_percent: 0,
  status: "open",
});
const rules = {
  rate_min_sen: 100,
  rate_max_sen: 100,
  tracking_days: 30,
  payout_first_day: 1,
  payout_last_day: 7,
  payout_min_my_sen: 2000,
  payout_min_foreign_sen: 10000,
  default_rate_sen: 100,
  default_min_views: 5000,
  default_max_per_clip_sen: 10000,
  tt_fee_sen: 3000,
  first_clips_reviewed: 3,
  platform_fee: false,
  support_email: "help@example.test",
};

/** What the stub API says: the open campaigns, and whether it answers at all. */
const api = { open: [7, 8], down: false };

const stub = http.createServer((request, response) => {
  const path = new URL(request.url, "http://api").pathname.replace("/api/clipper", "");
  const send = (status, body) => response.writeHead(status, { "Content-Type": "application/json" }).end(JSON.stringify(body));
  if (api.down) return send(503, { message: "down" });
  if (path === "/status") return send(200, { open: true, launched: true, terms_version: 3, rules });
  if (path === "/browse-campaigns" || path === "/open-campaigns") return send(200, { campaigns: api.open.map(card) });
  const id = Number(/^\/browse-campaigns\/(\d+)$/.exec(path)?.[1]);
  return api.open.includes(id) ? send(200, { campaign: { ...card(id), brief: "The brief.", must_include: null, source_count: 1 } }) : send(404, { message: "" });
});

function get(path) {
  return new Promise((resolve, reject) => {
    http
      .get({ host: "127.0.0.1", port: SITE_PORT, path, headers: { Host: "clippers.localhost", "User-Agent": "Googlebot/2.1" } }, (response) => {
        let body = "";
        response.on("data", (chunk) => (body += chunk));
        response.on("end", () => resolve({ status: response.statusCode, body, robots: [...body.matchAll(/<meta name="robots" content="([^"]*)"/g)].map((m) => m[1]) }));
      })
      .on("error", reject);
  });
}
const links = (body) => [...body.matchAll(/<a\b[^>]*?\shref="([^"]*)"/g)].map((m) => m[1]);
/** The campaign reads are kept for the current clock minute. */
const nextMinute = () => new Promise((resolve) => setTimeout(resolve, 60_000 - (Date.now() % 60_000) + 250));

const clearDataCache = () => rmSync(".next/cache/fetch-cache", { recursive: true, force: true });

let site;
async function startSite() {
  site = spawn(process.execPath, ["node_modules/next/dist/bin/next", "start", "-p", String(SITE_PORT)], { stdio: "ignore" });
  for (let i = 0; i < 60; i++) {
    if (await get("/robots.txt").then(() => true, () => false)) return;
    await new Promise((resolve) => setTimeout(resolve, 500));
  }
  throw new Error("next start did not answer");
}
async function stopSite() {
  const gone = new Promise((resolve) => site.once("exit", resolve));
  site.kill();
  await gone;
}

before(async () => {
  clearDataCache();
  await new Promise((resolve) => stub.listen(API_PORT, "127.0.0.1", resolve));
  await startSite();
});
after(async () => {
  await stopSite();
  stub.closeAllConnections();
  stub.close();
});

test("every public page is indexable and links to its other languages", async () => {
  for (const [page, others] of [
    ["/", ["/id", "/en"]],
    ["/campaigns", ["/id/campaigns", "/en/campaigns"]],
    ["/campaigns/7", ["/id/campaigns/7", "/en/campaigns/7"]],
    ["/terms", ["/id/terms", "/en/terms"]],
    ["/id/privacy", ["/privacy", "/en/privacy"]],
  ]) {
    const { status, robots, body } = await get(page);
    assert.equal(status, 200, page);
    assert.deepEqual(robots, ["index, follow"], page);
    for (const other of others) assert.ok(links(body).includes(other), `${page} links to ${other}`);
  }
});

test("the landing's first HTML links to the list and to each open campaign", async () => {
  const found = links((await get("/en")).body);
  for (const href of ["/en/campaigns", "/en/campaigns/7", "/en/campaigns/8"]) assert.ok(found.includes(href), href);
});

test("the page address decides the language, and nothing else is indexed", async () => {
  assert.match((await get("/id")).body, /<html[^>]* lang="id"/);
  assert.deepEqual((await get("/login")).robots, ["noindex, nofollow"]);
  assert.equal((await get("/campaigns/999")).status, 404);
});

test("a campaign that closes is a 404 and out of the sitemap within a minute, though its page was cached", { timeout: 150_000 }, async () => {
  for (const path of ["/campaigns/7", "/id/campaigns/7", "/sitemap.xml"]) assert.equal((await get(path)).status, 200, path);
  api.open = [8];
  await nextMinute();

  for (const path of ["/campaigns/7", "/id/campaigns/7"]) {
    const closed = await get(path);
    assert.equal(closed.status, 404, path);
    assert.ok(closed.robots.every((r) => r.startsWith("noindex")), path);
  }
  assert.equal((await get("/campaigns/8")).status, 200);
  const sitemap = (await get("/sitemap.xml")).body;
  assert.ok(sitemap.includes("/campaigns/8<") && !sitemap.includes("/campaigns/7<"));

  // Opened again: its page is back, not a cached "gone".
  api.open = [7, 8];
  await nextMinute();
  assert.equal((await get("/campaigns/7")).status, 200);
});

test("an API that does not answer never reads as 'gone' or 'do not index'", { timeout: 60_000 }, async () => {
  // The worst case: a new server with nothing cached.
  await stopSite();
  clearDataCache();
  api.down = true;
  await startSite();

  for (const path of ["/campaigns", "/campaigns/7", "/sitemap.xml"]) assert.equal((await get(path)).status, 500, path);
  assert.equal((await get("/llms.txt")).status, 503);
  // The pages that need no campaign still answer, still indexable.
  for (const path of ["/", "/terms"]) {
    const page = await get(path);
    assert.equal(page.status, 200, path);
    assert.deepEqual(page.robots, ["index, follow"], path);
  }
  assert.match((await get("/robots.txt")).body, /Sitemap: /);
});
