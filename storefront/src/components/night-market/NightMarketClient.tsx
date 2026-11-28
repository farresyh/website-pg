"use client";

import Image from "next/image";
import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from "react";
import { ArrowsClockwise, Moon, ShareNetwork } from "@phosphor-icons/react/dist/ssr";
import Button from "@/components/ui/Button";
import OtpInput from "@/components/order/OtpInput";
import NightMarketCardTile from "@/components/night-market/NightMarketCardTile";
import NightMarketAlertsOptIn from "@/components/night-market/NightMarketAlertsOptIn";
import { useMembershipToken } from "@/hooks/useMembershipToken";
import { ApiError } from "@/lib/api-client";
import { sendOtp, verifyOtp } from "@/lib/membership";
import { clearMembershipToken, setMembershipToken } from "@/lib/membership-session";
import {
  dealNightMarketCards,
  getNightMarketCards,
  swapNightMarketCards,
  type NightMarketState,
} from "@/lib/night-market";
import { timeLeft } from "@/lib/night-market-display";

/**
 * ADR-141 decisions 4, 6, 23–25 (item 187 PR 4a): the Night Market page.
 * Closed: a countdown to Friday 20:00 and four face-down cards. Open and
 * not verified: the email + code step (the membership OTP session, which
 * Night Market shares, decision 2). Open and verified: a game to pick
 * (no history) or the four cards, which flip once on the week's first open,
 * one free swap, and share. Every fetch is client-side with the token.
 */

type View =
  | { kind: "loading" }
  | { kind: "error"; message: string }
  | { kind: "unverified"; closesAt: string | null }
  | { kind: "ready"; state: NightMarketState };

const FACE_DOWN = [null, null, null, null];

// A 30-second clock for the countdowns; null on the server, so the first
// render never disagrees with the visitor's clock.
function subscribeClock(callback: () => void): () => void {
  const timer = setInterval(callback, 30_000);
  return () => clearInterval(timer);
}
const readClock = () => Math.floor(Date.now() / 30_000) * 30_000;
const noClockOnServer = () => null;

async function fetchView(token: string | null): Promise<View> {
  try {
    return { kind: "ready", state: await getNightMarketCards(token) };
  } catch (err) {
    if (err instanceof ApiError && err.status === 401) {
      // No token, or one that expired: ask for the email again.
      if (token) clearMembershipToken();
      return { kind: "unverified", closesAt: null };
    }
    return { kind: "error", message: "Couldn't load Night Market. Check your connection and try again." };
  }
}

export default function NightMarketClient() {
  const token = useMembershipToken();
  const [view, setView] = useState<View>({ kind: "loading" });
  const now = useSyncExternalStore(subscribeClock, readClock, noClockOnServer);

  const load = useCallback(() => {
    fetchView(token).then(setView);
  }, [token]);

  useEffect(() => {
    let cancelled = false;
    fetchView(token).then((next) => {
      if (!cancelled) setView(next);
    });
    return () => {
      cancelled = true;
    };
  }, [token]);

  // Decision 25: the page follows the clock — a window opening or closing reloads it.
  const closesAt = view.kind === "ready" && view.state.state !== "closed" ? view.state.closes_at : null;
  const opensAt = view.kind === "ready" && view.state.state === "closed" ? view.state.opens_at : null;
  const edge = closesAt ?? opensAt;
  const edgePassed = now !== null && edge !== null && timeLeft(edge, now).done;
  useEffect(() => {
    if (!edgePassed) return;
    let cancelled = false;
    fetchView(token).then((next) => {
      if (!cancelled) setView(next);
    });
    return () => {
      cancelled = true;
    };
  }, [edgePassed, token]);

  // Each step (verify → pick a game → cards → swap) swaps the content for a
  // shorter or taller one; Safari keeps the old scroll offset and lands the
  // visitor on the footer. Bring the new step into view instead.
  const stage = view.kind === "ready" ? `${view.state.state}:${view.state.state === "cards" ? view.state.cards.map((c) => c.id).join("-") : ""}` : view.kind;
  const lastStage = useRef<string | null>(null);
  useEffect(() => {
    if (lastStage.current !== null && lastStage.current !== "loading" && lastStage.current !== stage) {
      window.scrollTo({ top: 0, behavior: "smooth" });
    }
    lastStage.current = stage;
  }, [stage]);

  if (view.kind === "loading") return <Shell hero={<Hero eyebrow="Night Market" title="Loading…" />} />;
  if (view.kind === "error") {
    return (
      <Shell hero={<Hero eyebrow="Night Market" title="Night Market" />}>
        <p className="text-sm text-danger">{view.message}</p>
        <Button onClick={load} variant="outline" size="sm" className="mt-3">Try again</Button>
      </Shell>
    );
  }

  if (view.kind === "unverified") {
    return (
      <Shell hero={<Hero eyebrow="Night Market · Open" title="Your cards are ready" subtitle="Verify your email to open them." />}>
        <VerifyEmail onVerified={(t) => setMembershipToken(t)} />
        <CardGrid cards={FACE_DOWN} faceUp={false} />
      </Shell>
    );
  }

  const state = view.state;

  if (state.state === "closed") {
    return (
      <Shell
        hero={
          <Hero eyebrow="Night Market" title="Opens Friday, 8 pm" subtitle="Four discount cards picked for you, every weekend.">
            <Countdown label="Opens in" iso={state.opens_at} now={now} />
          </Hero>
        }
      >
        <h2 className="font-display text-base font-bold">This week&apos;s cards</h2>
        <p className="text-xs text-on-surface-variant">They open Friday at 8 pm. Verify your email early.</p>
        {!token && <VerifyEmail onVerified={(t) => setMembershipToken(t)} />}
        <CardGrid cards={FACE_DOWN} faceUp={false} />
        <NightMarketAlertsOptIn token={token} />
      </Shell>
    );
  }

  const openHero = (title: string, subtitle: string) => (
    <Hero eyebrow="Night Market · Open" title={title} subtitle={subtitle}>
      <Countdown label="Closes in" iso={state.closes_at} now={now} />
    </Hero>
  );

  if (state.state === "pick_game") {
    return (
      <Shell hero={openHero("Your cards are ready", "Pick a game to get your cards.")}>
        <PickGame state={state} token={token} onDealt={(next) => setView({ kind: "ready", state: next })} />
      </Shell>
    );
  }

  return (
    <Shell hero={openHero("Your picks this week", "Each card can be used once, until Sunday 11:59 pm.")}>
      <OpenCards key={state.cards.map((c) => c.id).join("-")} state={state} token={token} onChange={(next) => setView({ kind: "ready", state: next })} />
      <NightMarketAlertsOptIn token={token} />
    </Shell>
  );
}

function OpenCards({
  state,
  token,
  onChange,
}: {
  state: Extract<NightMarketState, { state: "cards" }>;
  token: string | null;
  onChange: (state: NightMarketState) => void;
}) {
  const allRevealed = state.cards.every((c) => c.revealed);
  // Decision 24: unrevealed cards flip one by one; revealed ones show directly.
  // A new set (after a swap) remounts this component (its key), so it flips again.
  const [flipped, setFlipped] = useState(0);
  const [reduceMotion] = useState(() => typeof window !== "undefined" && window.matchMedia("(prefers-reduced-motion: reduce)").matches);
  const flippedCount = allRevealed || reduceMotion ? state.cards.length : flipped;
  const [confirming, setConfirming] = useState(false);
  const [swapping, setSwapping] = useState(false);
  const [swapError, setSwapError] = useState<string | null>(null);

  useEffect(() => {
    if (allRevealed || reduceMotion) return;
    const timers = state.cards.map((_, i) => setTimeout(() => setFlipped(i + 1), 450 + i * 280));
    return () => timers.forEach(clearTimeout);
  }, [allRevealed, reduceMotion, state.cards]);

  async function swap() {
    if (!token) return;
    setSwapping(true);
    setSwapError(null);
    try {
      onChange(await swapNightMarketCards(token));
      setConfirming(false);
    } catch (err) {
      setSwapError(err instanceof ApiError ? err.message : "Couldn't swap your cards. Try again.");
    } finally {
      setSwapping(false);
    }
  }

  async function share() {
    const url = window.location.href;
    try {
      if (navigator.share) await navigator.share({ title: "Night Market", url });
      else await navigator.clipboard.writeText(url);
    } catch {
      // The visitor closed the share sheet.
    }
  }

  return (
    <>
      <CardGrid cards={state.cards} faceUp flippedCount={flippedCount} />

      {confirming ? (
        <div className="mt-4 rounded-lg border-2 border-ink bg-surface-container-lowest p-3 neo-sm">
          <p className="text-sm">Swap your unused cards? Cards you&apos;ve bought stay.</p>
          <div className="mt-3 flex gap-2">
            <Button onClick={swap} size="sm" disabled={swapping}>{swapping ? "Swapping…" : "Swap"}</Button>
            <Button onClick={() => setConfirming(false)} size="sm" variant="outline" disabled={swapping}>Cancel</Button>
          </div>
          {swapError && <p className="mt-2 text-xs text-danger">{swapError}</p>}
        </div>
      ) : (
        <button
          type="button"
          onClick={() => setConfirming(true)}
          disabled={!state.reroll_available}
          className="mt-4 flex min-h-11 w-full items-center justify-center gap-2 rounded-lg border-2 border-dashed border-ink font-display text-[13px] font-bold uppercase tracking-wide disabled:border-outline-variant disabled:text-on-surface-variant"
        >
          <ArrowsClockwise size={16} weight="bold" />
          {state.reroll_available ? "Swap cards (1 free swap)" : "Swap used this week"}
        </button>
      )}

      <button
        type="button"
        onClick={share}
        className="mt-3 flex min-h-11 w-full items-center justify-center gap-2 font-display text-[13px] font-bold uppercase tracking-wide text-primary-on-surface"
      >
        <ShareNetwork size={16} weight="bold" />
        Share
      </button>

      <p className="mt-3 text-[11px] leading-relaxed text-on-surface-variant">
        Bought cards stay. Prices follow today&apos;s cost and lock at checkout. Can&apos;t be combined with a promo code.
      </p>
    </>
  );
}

function PickGame({
  state,
  token,
  onDealt,
}: {
  state: Extract<NightMarketState, { state: "pick_game" }>;
  token: string | null;
  onDealt: (state: NightMarketState) => void;
}) {
  const [busy, setBusy] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);

  async function pick(gameId: number) {
    if (!token) return;
    setBusy(gameId);
    setError(null);
    try {
      onDealt(await dealNightMarketCards(token, gameId));
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Couldn't get your cards. Try again.");
      setBusy(null);
    }
  }

  return (
    <>
      <h2 className="font-display text-base font-bold">Pick a game to get your cards</h2>
      <p className="text-xs text-on-surface-variant">We&apos;ll deal you this week&apos;s best sellers for it.</p>
      <div className="mt-3 grid grid-cols-3 gap-3">
        {state.games.map((game) => (
          <button
            key={game.id}
            type="button"
            onClick={() => pick(game.id)}
            disabled={busy !== null}
            className="flex flex-col overflow-hidden rounded-lg border-2 border-ink bg-surface-container-lowest text-left neo-sm disabled:opacity-60"
          >
            <span className="relative aspect-square w-full bg-surface-container">
              {game.image_url && <Image src={game.image_url} alt="" fill sizes="120px" className="object-cover" />}
            </span>
            <span className="p-1.5 font-display text-[11px] font-bold leading-tight">{busy === game.id ? "Dealing…" : game.name}</span>
          </button>
        ))}
      </div>
      {error && <p className="mt-2 text-xs text-danger">{error}</p>}
    </>
  );
}

function VerifyEmail({ onVerified }: { onVerified: (token: string) => void }) {
  const [step, setStep] = useState<"email" | "code">("email");
  const [email, setEmail] = useState("");
  const [code, setCode] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function send() {
    setBusy(true);
    setError(null);
    try {
      await sendOtp(email.trim());
      setStep("code");
      setCode("");
    } catch (err) {
      setError(err instanceof ApiError && err.status === 429 ? "Too many attempts. Try again later." : err instanceof ApiError ? err.message : "Couldn't send the code. Try again.");
    } finally {
      setBusy(false);
    }
  }

  async function verify() {
    setBusy(true);
    setError(null);
    try {
      onVerified(await verifyOtp(email.trim(), code));
    } catch (err) {
      setError(err instanceof ApiError && err.status === 429 ? "Too many attempts. Try again later." : "That code is invalid or has expired.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="my-4 rounded-lg border-2 border-ink bg-surface-container-lowest p-4 neo">
      <h2 className="font-display text-[17px] font-bold">Verify your email to open your cards</h2>
      {step === "email" ? (
        <>
          <p className="mt-1 text-[13px] text-on-surface-variant">
            We&apos;ll send a 6-digit code. Your cards are picked from what you usually top up.
          </p>
          <label htmlFor="nm-email" className="sr-only">Email address</label>
          <input
            id="nm-email"
            type="email"
            autoComplete="email"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            placeholder="Email address"
            className="mt-3 w-full rounded-md border-2 border-ink bg-surface px-3 py-2.5 text-sm focus:border-primary focus:outline-none"
          />
          <Button onClick={send} disabled={busy || !email.includes("@")} className="mt-3 w-full">
            {busy ? "Sending…" : "Send code"}
          </Button>
        </>
      ) : (
        <>
          <p className="mt-1 text-[13px] text-on-surface-variant">Enter the code sent to {email.trim()}</p>
          <div className="mt-3">
            <OtpInput value={code} onChange={setCode} disabled={busy} />
          </div>
          <Button onClick={verify} disabled={busy || code.length !== 6} className="mt-3 w-full">
            {busy ? "Verifying…" : "Verify"}
          </Button>
          <div className="mt-2 flex justify-between text-[12.5px] font-semibold text-primary-on-surface">
            <button type="button" onClick={send} disabled={busy} className="underline underline-offset-2">Resend code</button>
            <button type="button" onClick={() => setStep("email")} disabled={busy} className="underline underline-offset-2">Use a different email</button>
          </div>
        </>
      )}
      {error && <p className="mt-2 text-xs text-danger">{error}</p>}
    </div>
  );
}

function CardGrid({ cards, faceUp, flippedCount }: { cards: (Extract<NightMarketState, { state: "cards" }>["cards"][number] | null)[]; faceUp: boolean; flippedCount?: number }) {
  return (
    <div className="mt-3 grid grid-cols-2 gap-3">
      {cards.map((card, i) => (
        <NightMarketCardTile key={card?.id ?? `down-${i}`} card={card} faceUp={faceUp && i < (flippedCount ?? cards.length)} />
      ))}
    </div>
  );
}

function Countdown({ label, iso, now }: { label: string; iso: string; now: number | null }) {
  const left = now === null ? null : timeLeft(iso, now);
  const units: [number | null, string][] = [
    [left?.days ?? null, "days"],
    [left?.hours ?? null, "hrs"],
    [left?.minutes ?? null, "min"],
  ];

  return (
    <div className="mt-3" role="timer" aria-label={left ? `${label} ${left.days} days ${left.hours} hours ${left.minutes} minutes` : label}>
      <p className="font-mono text-[10px] font-bold uppercase tracking-[0.12em] text-on-nav-muted">{label}</p>
      <div className="mt-1 flex gap-1.5">
        {units.map(([value, unit]) => (
          <span key={unit} className="min-w-11 rounded-md bg-surface px-2 py-1 text-center font-mono text-[15px] font-bold text-on-surface">
            {value === null ? "--" : String(value).padStart(2, "0")}
            <small className="block font-sans text-[9px] font-semibold text-on-surface-variant">{unit}</small>
          </span>
        ))}
      </div>
    </div>
  );
}

function Hero({ eyebrow, title, subtitle, children }: { eyebrow: string; title: string; subtitle?: string; children?: React.ReactNode }) {
  return (
    <section className="relative overflow-hidden border-b-2 border-ink bg-nav px-4 pb-5 pt-4 text-on-nav">
      <Moon aria-hidden size={44} weight="fill" className="absolute right-4 top-3 text-warning" />
      <p className="font-mono text-[11px] font-bold uppercase tracking-[0.12em] text-warning">{eyebrow}</p>
      <h1 className="mt-1.5 pr-14 font-display text-[26px] font-bold leading-[1.1]">{title}</h1>
      {subtitle && <p className="mt-1.5 text-[13px] text-on-nav-muted">{subtitle}</p>}
      {children}
    </section>
  );
}

function Shell({ hero, children }: { hero: React.ReactNode; children?: React.ReactNode }) {
  return (
    <div className="mx-auto max-w-[560px]">
      {hero}
      <div className="px-4 py-4">{children}</div>
    </div>
  );
}
