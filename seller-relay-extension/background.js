// ADR-146 2026-12-10 addendum: relays the seller optimizer's Digiflazz panel
// calls through this Chrome. The server decides everything; this only fetches
// the calls on allowlist.json inside a pinned panel tab and posts the answers
// back. It never solves a Cloudflare check: it reports it.

const PANEL = "https://member.digiflazz.com";
const SERVER = "https://api.pekangame.space";
const VERSION = chrome.runtime.getManifest().version;
// Plain path characters only: no "..", query, fragment or host can slip in.
const SAFE_PATH = /^\/[A-Za-z0-9_\-/]*$/;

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

async function loop() {
  if (busy) return;
  const { token } = await chrome.storage.local.get("token");
  if (!token) return status({ error: "No token. Open the extension's options and paste it." });

  busy = true;
  try {
    let tab = await panelTab();
    let state = await tabState(tab.id);
    let answer = null;

    for (;;) {
      const res = await fetch(`${SERVER}/api/seller-relay/poll`, {
        method: "POST",
        headers: { Authorization: `Bearer ${token}`, "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ state, version: VERSION, answer }),
      });
      if (!res.ok) return status({ state, error: `Server answered HTTP ${res.status}.` });

      const next = await res.json();
      answer = null;
      await status({ state, running: next.poll_seconds === 0 });

      if (!next.request) {
        if (next.poll_seconds > 0) break;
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
    }
  } catch (e) {
    await status({ error: String(e) });
  } finally {
    busy = false;
  }
}

async function relay(tabId, call) {
  if (!(await allowed(call.method, call.path))) {
    return { id: call.id, status: 0, headers: {}, body: "Refused by the extension: not on its allowlist." };
  }
  const [{ result }] = await chrome.scripting.executeScript({ target: { tabId }, func: pageFetch, args: [call] });
  return { id: call.id, ...result };
}

// Runs inside the panel tab, so the request is the page's own: its cookies, its Cloudflare clearance.
async function pageFetch(call) {
  let url = call.path;
  const init = { method: call.method, headers: { ...call.headers }, credentials: "include", redirect: "manual" };
  if (call.method === "GET") {
    const query = new URLSearchParams(call.data || {}).toString();
    if (query) url += `?${query}`;
  } else {
    init.headers["Content-Type"] = "application/json";
    init.body = JSON.stringify(call.data || {});
  }
  const res = await fetch(url, init);
  if (res.type === "opaqueredirect") return { status: 302, headers: {}, body: "" };
  const headers = {};
  res.headers.forEach((value, name) => (headers[name] = value));
  return { status: res.status, headers, body: await res.text() };
}

async function panelTab() {
  const tabs = await chrome.tabs.query({ url: `${PANEL}/*` });
  const tab = tabs.find((t) => t.pinned) ?? tabs[0] ?? (await chrome.tabs.create({ url: `${PANEL}/buyer-area/product`, pinned: true, active: false }));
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
