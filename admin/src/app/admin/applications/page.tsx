"use client";

/**
 * ADR-133 decision 6 (PR 3c): reseller applications, the admin side of the public KYC form on
 * `onboarding.pekangame.space`. Laid out like /admin/orders (title row with Updated and Refresh,
 * underline status tabs, table, View), with the detail at `?application=<id>`.
 */

import { Suspense, useEffect, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import PageHeader from "@/components/common/PageHeader";
import { Button } from "@/components/ui/button";
import { Switch } from "@/components/ui/switch";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { StatusText } from "@/components/orders/StatusText";
import InviteApplicantModal from "@/components/partner-applications/InviteApplicantModal";
import ApplicationDetailView from "@/components/partner-applications/ApplicationDetailView";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { formatDateTime } from "@/lib/datetime";
import {
  getApplication,
  getApplicationSettings,
  listApplications,
  STATUS_LABELS,
  STATUS_SEVERITY,
  updateApplicationSettings,
  type ApplicationDetail,
  type ApplicationStatus,
} from "@/lib/partner-applications";

const TABS: { value: ApplicationStatus | "all"; label: string }[] = [
  { value: "all", label: "All" },
  { value: "invited", label: "Waiting for documents" },
  { value: "awaiting_payment", label: "Waiting for payment" },
  { value: "approved", label: "Approved" },
  { value: "email_pending", label: "Email not confirmed" },
  { value: "declined", label: "Declined" },
];

function ApplicationsPageInner() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const selectedId = Number(searchParams.get("application")) || null;

  const [status, setStatus] = useState<ApplicationStatus | "all">("all");
  const [pageNumber, setPageNumber] = useState(1);
  const [selected, setSelected] = useState<ApplicationDetail | null>(null);
  const [open, setOpen] = useState<boolean | null>(null);
  const [inviteOpen, setInviteOpen] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const session = useClientSession();
  const applications = useListQuery(session ? JSON.stringify({ status, pageNumber }) : null, () => listApplications(status, pageNumber));
  const page = applications.data;
  const listError = listErrorMessage(applications.error, "Could not load applications.");

  useEffect(() => {
    if (!getClientSession()) router.replace("/login");
  }, [router]);

  useEffect(() => {
    getApplicationSettings().then((s) => setOpen(s.partner_applications_open), () => setOpen(null));
  }, []);

  useEffect(() => {
    if (selectedId === null) return;
    getApplication(selectedId)
      .then(setSelected)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load this application."));
  }, [selectedId]);

  const show = (id: number) => router.push(`/admin/applications?application=${id}`);
  const back = () => {
    setSelected(null);
    router.replace("/admin/applications");
    applications.reload();
  };

  async function toggleOpen(next: boolean) {
    try {
      setOpen((await updateApplicationSettings(next)).partner_applications_open);
      notify.success(next ? "Public applications are open" : "Public applications are closed");
    } catch (err) {
      notify.error(err instanceof ApiError ? err.message : "Could not change the switch.");
    }
  }

  if (selectedId !== null && selected?.id === selectedId) {
    return (
      <ApplicationDetailView
        application={selected}
        onBack={back}
        onChanged={setSelected}
        onDeleted={back}
      />
    );
  }

  return (
    <div>
      <PageHeader
        title="Reseller applications"
        description="People who applied at onboarding.pekangame.space, and people you invited. Once their email is confirmed they send their documents, choose a tier and pay the first top-up, which opens the account."
        updatedAt={applications.updatedAt}
        onRefresh={applications.reload}
      >
        <Button size="small" onClick={() => setInviteOpen(true)}>
          <PlusIcon />
          Invite directly
        </Button>
      </PageHeader>

      {open !== null && (
        <div className="mb-4 flex flex-wrap items-center gap-3 rounded-lg border border-border bg-surface px-5 py-4">
          <Switch checked={open} onChange={toggleOpen} ariaLabel="Public applications open" />
          <div className="text-sm">
            <p className="font-medium text-ink">Public applications {open ? "open" : "closed"}</p>
            <p className="text-theme-xs text-ink-muted">
              {open
                ? "Anyone can fill in the public form."
                : "The public form says applications are closed. Links already sent and Invite directly still work."}
            </p>
          </div>
        </div>
      )}

      {(error ?? listError) && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error ?? listError}</p>}

      <div className="mb-4 flex flex-wrap gap-1 border-b border-border">
        {TABS.map((tab) => {
          const count = tab.value === "all" ? null : page?.counts[tab.value];
          return (
            <button
              key={tab.value}
              onClick={() => {
                setStatus(tab.value);
                setPageNumber(1);
              }}
              className={`border-b-2 px-3 py-1.5 text-sm font-medium ${status === tab.value ? "border-cyan-ink text-cyan-ink" : "border-transparent text-ink-muted hover:text-ink"}`}
            >
              {tab.label}
              {count ? <span className="ml-1.5 text-theme-xs text-ink-subtle">{count}</span> : null}
            </button>
          );
        })}
      </div>

      <CardTable
        className=""
        headers={["Applicant", "Contact", "Documents", "Status", "Received", "Actions"]}
        rows={page?.data ?? []}
        loading={applications.loading}
        empty="No applications here."
        cells={(a) => [
          [
            TD_STRONG,
            <>
              {a.business_name || a.owner_name}
              <p className="text-theme-xs font-normal text-ink-muted">
                {a.business_name ? `${a.owner_name} · ` : ""}
                {a.applicant_type === "company" ? "Company" : "Individual"}
              </p>
              {a.source === "admin" && <Tag severity="secondary" className="mt-1">Invited directly</Tag>}
            </>,
          ],
          [
            TD,
            <>
              {a.email}
              <p className="text-theme-xs text-ink-subtle">{a.phone}</p>
            </>,
          ],
          [TD, a.documents_count || "—"],
          [TD, <StatusText key="status" severity={STATUS_SEVERITY[a.status]}>{STATUS_LABELS[a.status]}</StatusText>],
          [`${TD} whitespace-nowrap`, formatDateTime(a.created_at)],
          [
            "px-5 py-4",
            <Button key="view" size="small" variant="outlined" onClick={() => show(a.id)}>
              View
            </Button>,
          ],
        ]}
      />

      {page && page.meta.last_page > 1 && (
        <div className="mt-4 flex items-center justify-between text-sm text-ink-muted">
          <span>
            Page {page.meta.current_page} of {page.meta.last_page} ({page.meta.total} total)
          </span>
          <div className="flex gap-2">
            <Button size="small" variant="outlined" disabled={page.meta.current_page <= 1} onClick={() => setPageNumber((p) => p - 1)}>
              Previous
            </Button>
            <Button size="small" variant="outlined" disabled={page.meta.current_page >= page.meta.last_page} onClick={() => setPageNumber((p) => p + 1)}>
              Next
            </Button>
          </div>
        </div>
      )}

      <InviteApplicantModal
        isOpen={inviteOpen}
        onClose={() => setInviteOpen(false)}
        onInvited={(application) => {
          setInviteOpen(false);
          notify.success(`Invite sent to ${application.email}`);
          show(application.id);
        }}
      />
    </div>
  );
}

export default function ApplicationsPage() {
  return (
    <Suspense fallback={<p className="text-sm text-ink-muted">Loading…</p>}>
      <ApplicationsPageInner />
    </Suspense>
  );
}
