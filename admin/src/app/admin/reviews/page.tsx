"use client";

/**
 * REV-1..5 (ADR-053) — admin moderation over guest-submitted reviews.
 * No public display exists anywhere (decision 6, submission itself is
 * built into storefront/src/components/order/RateOrderModal.tsx).
 */

import { Suspense, useEffect, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import {
  DataTable,
  DataTableTableContainer,
  DataTableTable,
  DataTableTHead,
  DataTableTHeadRow,
  DataTableTHeadCell,
  DataTableTBody,
  DataTableRow,
  DataTableCell,
} from "@/components/ui/datatable";
import {
  Dialog,
  DialogPortal,
  DialogBackdrop,
  DialogPositioner,
  DialogPopup,
  DialogHeader,
  DialogHeaderActions,
  DialogClose,
  DialogTitle,
  DialogContent,
  DialogFooter,
} from "@/components/ui/dialog";
import { Times as CloseIcon } from "@primeicons/react/times";
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type Review,
  type ReviewStatus,
  listReviews,
  approveReview,
  rejectReview,
  bulkApproveReviews,
} from "@/lib/reviews";
import { type Game, listGames } from "@/lib/games";
import { OptionSelect } from "@/components/ui/option-select";

const STATUS_OPTIONS = [
  { label: "All statuses", value: "" },
  { label: "Pending", value: "pending" },
  { label: "Approved", value: "approved" },
  { label: "Rejected", value: "rejected" },
];
const RATING_OPTIONS = [{ label: "All ratings", value: "" }, ...[5, 4, 3, 2, 1].map((r) => ({ label: `${r} star${r > 1 ? "s" : ""}`, value: String(r) }))];

const STATUS_SEVERITY: Record<ReviewStatus, "warn" | "success" | "danger"> = {
  pending: "warn",
  approved: "success",
  rejected: "danger",
};

export default function ReviewsPage() {
  return (
    <Suspense fallback={<p className="text-sm text-ink-muted">Loading…</p>}>
      <ReviewsPageInner />
    </Suspense>
  );
}

function ReviewsPageInner() {
  const searchParams = useSearchParams();
  const router = useRouter();
  const session = useClientSession();

  const [games, setGames] = useState<Game[]>([]);
  const [actingId, setActingId] = useState<number | null>(null);
  const [bulkApproving, setBulkApproving] = useState(false);
  const [confirmingBulkApprove, setConfirmingBulkApprove] = useState(false);

  // A deep link (?status=pending from the Dashboard) opens on that filter.
  const [status, setStatus] = useState(() => searchParams.get("status") ?? "");
  const [rating, setRating] = useState("");
  const [gameId, setGameId] = useState("");
  const [withCommentOnly, setWithCommentOnly] = useState(false);
  const [page, setPage] = useState(1);

  const filters = {
    status: (status || undefined) as ReviewStatus | undefined,
    rating: rating ? Number(rating) : undefined,
    game_id: gameId ? Number(gameId) : undefined,
    with_comment_only: withCommentOnly || undefined,
    page,
  };
  const reviews = useListQuery(session ? JSON.stringify(filters) : null, () => listReviews(filters));
  const data = reviews.data;
  const error = listErrorMessage(reviews.error, "Could not load reviews.");

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    listGames().then(setGames).catch(() => undefined);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);


  async function handleApprove(review: Review) {
    if (!session) return;
    setActingId(review.id);
    try {
      await approveReview(review.id);
      notify.success("Review approved");
      reviews.reload();
    } catch (err) {
      notify.error("Could not approve this review", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setActingId(null);
    }
  }

  async function handleReject(review: Review) {
    if (!session) return;
    setActingId(review.id);
    try {
      await rejectReview(review.id);
      notify.success("Review rejected");
      reviews.reload();
    } catch (err) {
      notify.error("Could not reject this review", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setActingId(null);
    }
  }

  async function handleBulkApprove() {
    if (!session) return;
    setConfirmingBulkApprove(false);
    setBulkApproving(true);
    try {
      await bulkApproveReviews();
      notify.success("Reviews approved");
      reviews.reload();
    } catch (err) {
      notify.error("Could not bulk-approve reviews", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setBulkApproving(false);
    }
  }

  return (
    <div>
      <div className="mb-6 flex flex-wrap items-center justify-between gap-2">
        <div>
          <h1 className="text-xl font-semibold text-ink">Reviews</h1>
          <p className="mt-1 text-sm text-ink-muted">
            Guest-submitted, order-linked reviews (ADR-053) — moderation only, no public display exists.
          </p>
        </div>
        <Button disabled={bulkApproving || !data?.stats.pending} onClick={() => setConfirmingBulkApprove(true)}>
          {bulkApproving ? "Approving…" : "Approve All Pending"}
        </Button>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error}
        </p>
      )}

      <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-5">
        <StatCard label="Pending" value={data?.stats.pending ?? 0} />
        <StatCard label="Approved" value={data?.stats.approved ?? 0} />
        <StatCard label="Rejected" value={data?.stats.rejected ?? 0} />
        <StatCard label="Total" value={data?.stats.total ?? 0} />
        <StatCard label="Average Rating" value={data?.stats.average_rating ?? 0} />
      </div>

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <OptionSelect
          ariaLabel="Status"
          className="w-40"
          value={status}
          options={STATUS_OPTIONS}
          placeholder="All statuses"
          onChange={(v) => {
            setStatus(v);
            setPage(1);
          }}
        />
        <OptionSelect
          ariaLabel="Rating"
          className="w-36"
          value={rating}
          options={RATING_OPTIONS}
          placeholder="All ratings"
          onChange={(v) => {
            setRating(v);
            setPage(1);
          }}
        />
        <OptionSelect
          ariaLabel="Game"
          className="w-48"
          value={gameId}
          options={[{ label: "All games", value: "" }, ...games.map((g) => ({ label: g.name, value: String(g.id) }))]}
          placeholder="All games"
          onChange={(v) => {
            setGameId(v);
            setPage(1);
          }}
        />
        <label className="flex items-center gap-2 text-sm text-ink-muted">
          <input
            type="checkbox"
            className="accent-cyan-600"
            checked={withCommentOnly}
            onChange={(e) => {
              setWithCommentOnly(e.target.checked);
              setPage(1);
            }}
          />
          With comment only
        </label>
      </div>

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={data?.reviews.data ?? []} dataKey="id" loading={reviews.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Rating</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Comment</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Customer</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Game</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Package</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Date</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const review = item as unknown as Review;

                    return (
                      <DataTableRow key={review.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">
                          {"★".repeat(review.rating)}
                          {"☆".repeat(5 - review.rating)}
                        </DataTableCell>
                        <DataTableCell className="max-w-[16rem] truncate px-5 py-4 text-theme-sm text-ink-muted">
                          {review.comment ?? "—"}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{review.order.customer_email}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{review.order.game?.name ?? "—"}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{review.order.package?.name ?? "—"}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={STATUS_SEVERITY[review.status]}>
                            {review.status}
                          </Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          {new Date(review.created_at).toLocaleDateString()}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          {review.status === "pending" ? (
                            <div className="flex gap-2">
                              <Button size="small" disabled={actingId === review.id} onClick={() => handleApprove(review)}>
                                Approve
                              </Button>
                              <Button size="small" severity="danger" disabled={actingId === review.id} onClick={() => handleReject(review)}>
                                Reject
                              </Button>
                            </div>
                          ) : (
                            <span className="text-ink-subtle">—</span>
                          )}
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {data?.reviews.data.length === 0 && (
            <p className="p-6 text-center text-sm text-ink-muted">No reviews yet.</p>
          )}
        </div>
      </div>

      {data && data.reviews.last_page > 1 && (
        <div className="mt-4 flex items-center justify-between text-sm text-ink-muted">
          <span>
            Page {data.reviews.current_page} of {data.reviews.last_page} ({data.reviews.total} total)
          </span>
          <div className="flex gap-2">
            <Button size="small" variant="outlined" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>
              Previous
            </Button>
            <Button size="small" variant="outlined" disabled={page >= data.reviews.last_page} onClick={() => setPage((p) => p + 1)}>
              Next
            </Button>
          </div>
        </div>
      )}

      <Dialog
        open={confirmingBulkApprove}
        onOpenChange={(e) => {
          if (!e.value) setConfirmingBulkApprove(false);
        }}
      >
        <DialogPortal>
          <DialogBackdrop />
          <DialogPositioner>
            <DialogPopup className="w-full max-w-md">
              <DialogHeader>
                <DialogTitle>Approve All Pending</DialogTitle>
                <DialogHeaderActions>
                  <DialogClose aria-label="Close">
                    <CloseIcon className="h-5 w-5" />
                  </DialogClose>
                </DialogHeaderActions>
              </DialogHeader>
              <DialogContent>
                <p className="text-sm text-ink-muted">
                  Approve all {data?.stats.pending ?? 0} pending review{data?.stats.pending === 1 ? "" : "s"}?
                </p>
              </DialogContent>
              <DialogFooter>
                <Button variant="outlined" onClick={() => setConfirmingBulkApprove(false)}>
                  Cancel
                </Button>
                <Button onClick={handleBulkApprove}>Approve All</Button>
              </DialogFooter>
            </DialogPopup>
          </DialogPositioner>
        </DialogPortal>
      </Dialog>
    </div>
  );
}

function StatCard({ label, value }: { label: string; value: number }) {
  return (
    <div className="rounded-lg border border-border bg-surface shadow-xs p-4">
      <p className="text-theme-xs text-ink-muted">{label}</p>
      <p className="mt-1 text-lg font-semibold text-ink">{value}</p>
    </div>
  );
}
