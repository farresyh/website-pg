// ADR-146 2026-12-10 addendum: relays the seller optimizer's Digiflazz panel
// calls through this Chrome. The server decides everything; this only fetches
// the calls on allowlist.json inside a pinned panel tab and posts the answers
// back. It never solves a Cloudflare check: it reports it.

const PANEL = "https://member.digiflazz.com";
const SERVER = "https://api.pekangame.space";
const VERSION = chrome.runtime.getManifest().version;
// Plain path characters only: no "..", query, fragment or host can slip in.
const SAFE_PATH = /^\/[A-Za-z0-9_\-/]*$/;

// 2026-12-11 addendum: the server keeps a call until its answer arrives, so a
// call lost mid-way (this worker stopped, the tab reloaded) comes back on the
// next poll. The last answer is kept in session storage, which outlives a
// stopped worker: it is re-sent first, and a call already answered is never
// fetched twice (the one write, a seller save, must not run again).
const POST_RETRY_SECONDS = [1, 2, 4, 8];
const RETRY_MS = 3000;
const PANEL_TIMEOUT_MS = 60000;
// Only what the server reads: a long header (a cookie, a CSP) must not get the answer refused.
const ANSWER_HEADERS = ["content-type", "cf-mitigated", "location"];

let allowlist = null;
let busy = false;

chrome.runtime.onInstalled.addListener(start);
chrome.runtime.onStartup.addListener(start);
chrome.alarms.onAlarm.addListener((alarm) => alarm.name === "poll" && loop());

function start() {
  chrome.alarms.create("poll", { periodInMinutes: 0.5 });
  loop();
}

async function allowed(method, path) {
  allowlist ??= await (await fetch(chrome.runtime.getURL("allowlist.json"))).json();
  if (!SAFE_PATH.test(path) || path.includes("//")) return false;
  return allowlist.some((a) => a.method === method && (a.exact ? path === a.path : path.startsWith(a.path)));
}

async function status(patch) {
  await chrome.storage.local.set({ status: { ...patch, at: new Date().toISOString() } });
}

// Kept apart from the status, which every poll rewrites, so the cause of a stop stays readable.
async function failed(message) {
  console.warn("Seller relay:", message);
  await chrome.storage.local.set({ lastError: { message, at: new Date().toISOString() } });
}

async function loop() {
  if (busy) return;
  const { token } = await chrome.storage.local.get("token");
  if (!token) return status({ error: "No token. Open the extension's options and paste it." });

  busy = true;
  let running = false;
  try {
    let tab = await panelTab();
    let state = await tabState(tab.id);
    let { last: answer = null } = await chrome.storage.session.get("last");

    for (;;) {
      const next = await post(token, { state, version: VERSION, answer });
      running = next.poll_seconds === 0;
      await status({ state, running });

      if (!next.request) {
        if (!running) break;
        answer = null;
        continue;
      }

      const { last } = await chrome.storage.session.get("last");
      if (last?.id === next.request.id) {
        answer = last;
        continue;
      }

      answer = await relay(tab.id, next.request);

      // A Cloudflare check: reload the tab once, as a person would, and try again. Never solve it.
      if (answer.status === 403 && answer.headers["cf-mitigated"]) {
        tab = await reload(tab.id);
        state = await tabState(tab.id);
        if (state === "ready") answer = await relay(tab.id, next.request);
        else state = "challenge";
      }
      await chrome.storage.session.set({ last: answer });
    }
  } catch (e) {
    await failed(String(e));
    await status({ error: String(e) });
  } finally {
    busy = false;
  }
  // Mid-run, carry on at once rather than wait up to 30 s for the alarm: the run gives up after 2 minutes.
  if (running) setTimeout(loop, RETRY_MS);
}

// One poll; a network failure or a busy server is retried, so an answer is not lost to a blip.
async function post(token, body) {
  for (const wait of [...POST_RETRY_SECONDS, null]) {
    try {
      const res = await fetch(`${SERVER}/api/seller-relay/poll`, {
        method: "POST",
        headers: { Authorization: `Bearer ${token}`, "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify(body),
      });
      if (res.ok) return res.json();
      if (wait === null || (res.status < 500 && res.status !== 429)) throw new Error(`Server answered HTTP ${res.status}: ${(await res.text()).slice(0, 300)}`);
    } catch (e) {
      if (wait === null || String(e).includes("Server answered")) throw e;
    }
    await new Promise((r) => setTimeout(r, wait * 1000));
  }
}

async function relay(tabId, call) {
  if (!(await allowed(call.method, call.path))) {
    return { id: call.id, status: 0, headers: {}, body: "Refused by the extension: not on its allowlist." };
  }
  const [{ result }] = await chrome.scripting.executeScript({ target: { tabId }, func: pageFetch, args: [call, PANEL_TIMEOUT_MS, ANSWER_HEADERS] });
  return { id: call.id, ...result };
}

// Runs inside the panel tab, so the request is the page's own: its cookies, its Cloudflare clearance.
// A panel that does not answer within the time limit answers status 0, which stops the run with that reason.
async function pageFetch(call, timeoutMs, keep) {
  let url = call.path;
  const init = { method: call.method, headers: { ...call.headers }, credentials: "include", redirect: "manual", signal: AbortSignal.timeout(timeoutMs) };
  if (call.method === "GET") {
    const query = new URLSearchParams(call.data || {}).toString();
    if (query) url += `?${query}`;
  } else {
    init.headers["Content-Type"] = "application/json";
    init.body = JSON.stringify(call.data || {});
  }
  try {
    const res = await fetch(url, init);
    if (res.type === "opaqueredirect") return { status: 302, headers: {}, body: "" };
    const headers = {};
    res.headers.forEach((value, name) => keep.includes(name) && (headers[name] = value));
    return { status: res.status, headers, body: await res.text() };
  } catch (e) {
    return { status: 0, headers: {}, body: `The panel did not answer in Chrome: ${e.name === "TimeoutError" ? `no answer within ${timeoutMs / 1000} seconds` : String(e)}` };
  }
}

async function panelTab() {
  const tabs = await chrome.tabs.query({ url: `${PANEL}/*` });
  const tab = tabs.find((t) => t.pinned) ?? tabs[0] ?? (await chrome.tabs.create({ url: `${PANEL}/buyer-area/product`, pinned: true, active: false }));
  // Memory Saver must not discard the tab mid-run.
  if (tab.autoDiscardable !== false) await chrome.tabs.update(tab.id, { autoDiscardable: false });
  return loaded(tab.id);
}

async function reload(tabId) {
  await chrome.tabs.reload(tabId);
  await new Promise((r) => setTimeout(r, 1000));
  return loaded(tabId);
}

async function loaded(tabId) {
  for (let i = 0; i < 60; i++) {
    const tab = await chrome.tabs.get(tabId);
    if (tab.status === "complete") return tab;
    await new Promise((r) => setTimeout(r, 500));
  }
  return chrome.tabs.get(tabId);
}

async function tabState(tabId) {
  const [{ result }] = await chrome.scripting.executeScript({
    target: { tabId },
    func: () => {
      if (/just a moment/i.test(document.title) || document.querySelector(".cf-turnstile, #challenge-form, [name='cf-turnstile-response']")) return "challenge";
      if (location.pathname.startsWith("/login")) return "login";
      return document.querySelector("meta[name='csrf-token']") ? "ready" : "login";
    },
  });
  return result;
}
