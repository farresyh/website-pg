"use client";

/** ADR-159 decision 10: one order at a time. Choose, check the player, confirm. */

import { useEffect, useState } from "react";
import Link from "next/link";
import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import { getOrderCatalog, getOrderingOpen, quoteOrder, type OrderGame, type OrderQuote } from "@/lib/ordering";
import { formatDisplayTime, formatRm } from "@/lib/format";
import { CardHead, EmptyState, ErrorNote, PageHeader, Panel, Skeleton, buttonClass } from "@/components/composites";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { OptionSelect } from "@/components/ui/option-select";
import ConfirmOrder from "@/components/orders/ConfirmOrder";

const LABEL = "text-[13px] font-semibold text-ink";

export default function NewOrderPage() {
  const [open, setOpen] = useState<boolean | null>(null);
  const [games, setGames] = useState<OrderGame[]>([]);
  const [gameCode, setGameCode] = useState("");
  const [productCode, setProductCode] = useState("");
  const [playerId, setPlayerId] = useState("");
  const [serverId, setServerId] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [checking, setChecking] = useState(false);
  // One key per confirmation shown: every press of its button is the same order.
  const [confirming, setConfirming] = useState<{ quote: OrderQuote; key: string } | null>(null);

  useEffect(() => {
    const session = getClientSession();
    if (!session) return;
    getOrderingOpen(session.token)
      .then(async (state) => {
        if (state.open) setGames((await getOrderCatalog(session.token)).games);
        setOpen(state.open);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the packages."));
  }, []);

  const game = games.find((g) => g.code === gameCode) ?? null;
  const extra = game?.checkout_input.field ?? null;

  function chooseGame(code: string) {
    setGameCode(code);
    setProductCode("");
    setServerId("");
    setFieldErrors({});
  }

  async function check(event: React.FormEvent) {
    event.preventDefault();
    const session = getClientSession();
    if (!session) return;

    setError(null);
    setFieldErrors({});
    setChecking(true);
    try {
      const quote = await quoteOrder(session.token, {
        product_code: productCode,
        player_id: playerId.trim(),
        server_id: extra === null ? null : serverId.trim(),
      });
      setConfirming({ quote, key: crypto.randomUUID() });
    } catch (err) {
      if (err instanceof ApiError && err.errors) setFieldErrors(err.errors);
      else setError(err instanceof ApiError ? err.message : "Could not reach the server. Please try again.");
    } finally {
      setChecking(false);
    }
  }

  if (confirming) {
    return (
      <div>
        <PageHeader title="Confirm your order" subtitle="Nothing is charged until you press Place order." />
        <ConfirmOrder quote={confirming.quote} idempotencyKey={confirming.key} onBack={() => setConfirming(null)} />
      </div>
    );
  }

  return (
    <div>
      <PageHeader title="New order" subtitle="Paid from your Purchase Balance at your own price." />
      {error && <ErrorNote message={error} />}

      {open === null && !error && <Skeleton className="h-[320px]" />}

      {(open === false || (open && games.length === 0)) && (
        <Panel>
          <EmptyState
            title={open ? "No packages to order right now" : "Ordering here is not open for your account yet"}
            text={open ? "Please try again later, or contact PekanGame." : "You can order through the API or the WhatsApp bot."}
            action={
              <Link href="/orders" className={buttonClass("secondary")}>
                Back to Orders
              </Link>
            }
          />
        </Panel>
      )}

      {open && games.length > 0 && (
        <Panel className="max-w-3xl">
          <CardHead title="What to top up" divided />
          <form onSubmit={check} className="flex flex-col gap-5 p-5">
            <div className="flex flex-col gap-1.5">
              <label htmlFor="order-game" className={LABEL}>
                Game
              </label>
              <OptionSelect
                id="order-game"
                ariaLabel="Game"
                placeholder="Choose a game"
                value={gameCode}
                options={games.map((g) => ({ value: g.code, label: g.name }))}
                onChange={chooseGame}
                className="min-h-11 sm:min-h-9"
              />
            </div>

            {game && (
              <fieldset>
                <legend className={`mb-2 ${LABEL}`}>Package</legend>
                <div className="grid max-h-[360px] gap-2 overflow-y-auto p-0.5 sm:grid-cols-2">
                  {game.packages.map((p) => (
                    <label
                      key={p.code}
                      className={`flex min-h-11 cursor-pointer items-center gap-3 rounded-md border px-3 py-2 has-focus-visible:outline-2 has-focus-visible:outline-focus-ring ${
                        productCode === p.code ? "border-cyan-600 bg-cyan-50" : "border-border-control bg-surface hover:bg-subtle"
                      }`}
                    >
                      <input type="radio" name="package" value={p.code} checked={productCode === p.code} onChange={() => setProductCode(p.code)} className="accent-cyan-600" required />
                      <span className="min-w-0 flex-1">
                        <span className="block truncate text-sm font-medium text-ink">{p.name}</span>
                        {p.available_at && <span className="block text-xs text-warning-ink">Delivery may wait until {formatDisplayTime(p.available_at)}</span>}
                      </span>
                      <span className="shrink-0 text-sm font-semibold text-ink">{formatRm(p.price_sen)}</span>
                    </label>
                  ))}
                </div>
              </fieldset>
            )}

            {game && (
              <div className="grid gap-4 sm:grid-cols-2">
                <div className="flex flex-col gap-1.5">
                  <label htmlFor="order-player" className={LABEL}>
                    Player ID
                  </label>
                  <Input
                    id="order-player"
                    value={playerId}
                    onChange={(e) => setPlayerId(e.target.value)}
                    inputMode={game.checkout_input.player_id_format === "numeric" ? "numeric" : "text"}
                    autoComplete="off"
                    maxLength={64}
                    required
                    error={!!fieldErrors.player_id}
                    hint={fieldErrors.player_id?.[0]}
                  />
                </div>
                {extra !== null && (
                  <div className="flex flex-col gap-1.5">
                    <label htmlFor="order-server" className={LABEL}>
                      {extra === "zone_id" ? "Zone" : "Server ID"}
                    </label>
                    {game.checkout_input.options ? (
                      <>
                        <OptionSelect
                          id="order-server"
                          ariaLabel="Zone"
                          placeholder="Choose"
                          value={serverId}
                          options={game.checkout_input.options.map((o) => ({ value: o, label: o }))}
                          onChange={setServerId}
                          className="min-h-11 sm:min-h-9"
                        />
                        {fieldErrors.server_id && <p className="text-xs text-danger-ink">{fieldErrors.server_id[0]}</p>}
                      </>
                    ) : (
                      <Input
                        id="order-server"
                        value={serverId}
                        onChange={(e) => setServerId(e.target.value)}
                        inputMode="numeric"
                        autoComplete="off"
                        maxLength={64}
                        required
                        error={!!fieldErrors.server_id}
                        hint={fieldErrors.server_id?.[0]}
                      />
                    )}
                  </div>
                )}
              </div>
            )}

            <div>
              <Button type="submit" disabled={checking || !productCode || !playerId.trim() || (extra !== null && !serverId.trim())}>
                {checking ? "Checking the player…" : "Check and continue"}
              </Button>
            </div>
          </form>
        </Panel>
      )}
    </div>
  );
}
