"use client";

/** ADR-029 addendum 2 decision 14: per-bot allow/block, feeding native app/robots.ts. */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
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
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { listCrawlerRules, createCrawlerRule, updateCrawlerRule, deleteCrawlerRule, getSeoSettings, updateSeoSettings, type CrawlerRule } from "@/lib/seo";
import SaveCrawlerRuleModal from "@/components/seo/SaveCrawlerRuleModal";
import { Textarea } from "@/components/ui/textarea";

export default function CrawlerRulesPage() {
  const router = useRouter();
  const session = useClientSession();
  const [error, setError] = useState<string | null>(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [editing, setEditing] = useState<CrawlerRule | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);

  const [defaultDisallow, setDefaultDisallow] = useState("");
  const [savingDefaults, setSavingDefaults] = useState(false);

  const list = useListQuery(session ? "rules" : null, listCrawlerRules);
  const rules = list.data;
  const listError = listErrorMessage(list.error, "Could not load crawler rules.");
  const refresh = list.reload;

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    getSeoSettings()
      .then((settings) => setDefaultDisallow((settings.crawler_default_disallow_paths ?? []).join("\n")))
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load default disallow paths."));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleSaveDefaults() {
    if (!session) return;
    setSavingDefaults(true);
    try {
      const paths = defaultDisallow.split("\n").map((p) => p.trim()).filter(Boolean);
      await updateSeoSettings({ crawler_default_disallow_paths: paths });
      notify.success("Default disallow paths saved");
    } catch (err) {
      notify.error("Could not save default disallow paths", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSavingDefaults(false);
    }
  }

  async function handleSubmit(values: Parameters<typeof createCrawlerRule>[0]) {
    if (!session) return;
    if (editing) {
      await updateCrawlerRule(editing.id, values);
      notify.success("Crawler rule updated");
    } else {
      await createCrawlerRule(values);
      notify.success("Crawler rule created");
    }
    setModalOpen(false);
    setEditing(null);
    refresh();
  }

  async function handleDelete(rule: CrawlerRule) {
    if (!session) return;
    setDeletingId(rule.id);
    try {
      await deleteCrawlerRule(rule.id);
      notify.success("Crawler rule deleted");
      refresh();
    } catch (err) {
      notify.error("Could not delete rule", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setDeletingId(null);
    }
  }

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">Crawler</h1>
          <p className="mt-1 text-sm text-ink-muted">Per-bot robots.txt rules — search engines, social-preview bots, AI-training bots.</p>
        </div>
        <Button size="small" onClick={() => { setEditing(null); setModalOpen(true); }}>
          <PlusIcon />
          Add Custom Rule
        </Button>
      </div>

      {(error ?? listError) && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error ?? listError}</p>
      )}

      <div className="mb-6 rounded-lg border border-border bg-surface shadow-xs p-5">
        <h2 className="mb-1 text-sm font-semibold text-ink">Default Disallow Paths (all bots)</h2>
        <p className="mb-4 text-theme-xs text-ink-muted">
          A robots.txt rule for a named bot (Googlebot, GPTBot, etc.) never inherits from &quot;*&quot; — a path here is merged into
          every <strong>Allowed</strong> bot below automatically, including ones added later, so it never needs re-entering per row.
        </p>
        <Textarea
          rows={3}
          value={defaultDisallow}
          onChange={(e) => setDefaultDisallow(e.target.value)}
          placeholder={"/order/status\n/api"}
          className="font-mono"
        />
        <div className="mt-3 flex items-center gap-3">
          <Button size="small" onClick={handleSaveDefaults} disabled={savingDefaults}>
            {savingDefaults ? "Saving…" : "Save Defaults"}
          </Button>
        </div>
      </div>

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={rules ?? []} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Bot</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">User-agent</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Crawl delay</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const r = item as unknown as CrawlerRule;

                    return (
                      <DataTableRow key={r.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">{r.bot_name}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{r.user_agent}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={r.is_allowed ? "success" : "danger"}>{r.is_allowed ? "Allowed" : "Blocked"}</Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{r.crawl_delay ?? "—"}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <div className="flex gap-3">
                            <button type="button" className="text-cyan-ink hover:underline" onClick={() => { setEditing(r); setModalOpen(true); }}>Edit</button>
                            <button type="button" className="text-danger-ink hover:underline" disabled={deletingId === r.id} onClick={() => handleDelete(r)}>Delete</button>
                          </div>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {rules?.length === 0 && <p className="p-6 text-center text-sm text-ink-muted">No crawler rules yet.</p>}
        </div>
      </div>

      <SaveCrawlerRuleModal
        isOpen={modalOpen}
        rule={editing}
        onClose={() => { setModalOpen(false); setEditing(null); }}
        onSubmit={handleSubmit}
      />
    </div>
  );
}
