"use client";

/**
 * ADR-148 decision 44, S5, W5, W10: the clippers, their balance and payout readiness. A super
 * admin suspends (sessions end, clips stop counting, no payout ticket opens: W5) or reactivates,
 * and closes an account on the clipper's request (Terms §9: platform data deleted at once, the
 * balance still paid, never reopened).
 */

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import { ApiError } from "@/lib/api-client";
import { rm } from "@/lib/campaigns";
import { useClientSession } from "@/hooks/useClientSession";
import { closeClipper, listClippers, markTestClipper, reactivateClipper, suspendClipper, type ClipperRow, type Paged } from "@/lib/pekanclip";

const STATUS = {
  active: { label: "Active", severity: "success" },
  suspended: { label: "Suspended", severity: "danger" },
  closed: { label: "Closed", severity: "secondary" },
} as const;

export default function ClippersPage() {
  const session = useClientSession();
  const superAdmin = session?.role === "super_admin";
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Paged<ClipperRow> | null>(null);
  const [busy, setBusy] = useState<number | null>(null);

  const load = useCallback(() => {
    listClippers(page).then(setData).catch(() => setData({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } }));
  }, [page]);

  useEffect(() => {
    if (session) load();
  }, [session, load]);

  async function toggle(c: ClipperRow) {
    let reason = "";
    if (c.status === "active") {
      reason = window.prompt(`Why suspend ${c.display_name}? They are signed out, their clips stop counting and no payout opens.`)?.trim() ?? "";
      if (reason.length < 3) return;
    }
    setBusy(c.id);
    try {
      if (c.status === "active") await suspendClipper(c.id, reason);
      else await reactivateClipper(c.id);
      notify.success(c.status === "active" ? "Clipper suspended" : "Clipper reactivated");
      load();
    } catch (err) {
      notify.error("Not done", err instanceof ApiError ? err.message : "Try again.");
    } finally {
      setBusy(null);
    }
  }

  async function toggleTest(c: ClipperRow) {
    setBusy(c.id);
    try {
      await markTestClipper(c.id, !c.is_test);
      notify.success(c.is_test ? "No longer a test clipper" : "Marked as a test clipper");
      load();
    } catch (err) {
      notify.error("Not done", err instanceof ApiError ? err.message : "Try again.");
    } finally {
      setBusy(null);
    }
  }

  async function close(c: ClipperRow) {
    const reason = window.prompt(
      `Close ${c.display_name}'s account? Their TikTok and YouTube data is deleted now and they can't sign in again. Their balance is still paid. This can't be undone.\n\nWhy (e.g. "Asked by email on 6 Dec"):`,
    )?.trim() ?? "";
    if (reason.length < 3) return;
    setBusy(c.id);
    try {
      await closeClipper(c.id, reason);
      notify.success("Account closed");
      load();
    } catch (err) {
      notify.error("Not done", err instanceof ApiError ? err.message : "Try again.");
    } finally {
      setBusy(null);
    }
  }

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-xl font-semibold text-ink">Clippers</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Balance is what PekanClip owes each clipper; the part held for review is paid only once its clips are approved.
        </p>
      </div>
      <CardTable
        title={<h2 className="text-base font-semibold text-ink">{data ? `${data.meta.total} clippers` : "Clippers"}</h2>}
        headers={["Clipper", "Status", "Clips", "Balance", "Held for review", "Bank", ""]}
        rows={data?.data ?? []}
        empty={data === null ? "Loading…" : "No clippers yet."}
        cells={(c) => [
          [TD_STRONG, <span key="n">{c.display_name} <span className="font-normal text-ink-subtle">({c.country})</span><span className="block text-theme-xs font-normal text-ink-subtle">{c.email}</span></span>],
          [TD, <span key="s">
            <Tag severity={STATUS[c.status].severity}>{STATUS[c.status].label}</Tag>
            {c.is_test && <Tag severity="info" className="ml-1">Test</Tag>}
            {c.status_reason && <span className="block text-theme-xs text-ink-subtle">{c.status_reason}</span>}
          </span>],
          [TD, c.clips > 0 ? <Link key="c" href={`/pekanclip/clips?clipper_id=${c.id}`} className="text-cyan-ink hover:underline">{c.clips}</Link> : "0"],
          [TD_STRONG, rm(c.balance_sen)],
          [TD, c.held_for_review_sen > 0 ? rm(c.held_for_review_sen) : "—"],
          [TD, c.bank_set ? `Set (${c.bank_country})` : <Tag key="b" severity="warn">Not set</Tag>],
          [TD, superAdmin && c.status !== "closed" && (
            <span key="a" className="flex gap-2">
              <Button size="small" variant="outlined" severity={c.status === "active" ? "danger" : undefined} disabled={busy === c.id} onClick={() => void toggle(c)}>
                {c.status === "active" ? "Suspend" : "Reactivate"}
              </Button>
              <Button size="small" variant="text" disabled={busy === c.id} onClick={() => void toggleTest(c)}>
                {c.is_test ? "Unmark test" : "Mark as test"}
              </Button>
              <Button size="small" variant="text" severity="danger" disabled={busy === c.id} onClick={() => void close(c)}>
                Close account
              </Button>
            </span>
          )],
        ]}
      />
      {data && data.meta.last_page > 1 && (
        <div className="mt-4 flex items-center justify-end gap-2 text-sm text-ink-muted">
          <Button size="small" variant="outlined" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>Previous</Button>
          <span>Page {data.meta.current_page} of {data.meta.last_page}</span>
          <Button size="small" variant="outlined" disabled={page >= data.meta.last_page} onClick={() => setPage((p) => p + 1)}>Next</Button>
        </div>
      )}
    </div>
  );
}
