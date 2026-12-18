"use client";

/**
 * ADR-155 decisions 13 and 14: AI agents (MCP). The switch (step-up), the
 * server address to paste into Claude, and each allowed agent with Revoke.
 */

import { useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Switch } from "@/components/ui/switch";
import { notify } from "@/components/ui/toast";
import { API_BASE_URL, ApiError } from "@/lib/api-client";
import { getMcpSettings, revokeMcpAgent, setMcpEnabled, type McpSettings } from "@/lib/mcp-settings";

const CARD = "rounded-lg border border-border bg-surface shadow-xs p-5";

function when(iso: string | null) {
  return iso ? new Date(iso).toLocaleString("en-MY", { timeZone: "Asia/Kuala_Lumpur", dateStyle: "medium", timeStyle: "short" }) : "Never";
}

export default function McpSection() {
  const [data, setData] = useState<McpSettings | null>(null);
  const [busy, setBusy] = useState(false);
  const serverUrl = `${API_BASE_URL}/mcp`;

  useEffect(() => {
    getMcpSettings()
      .then(setData)
      .catch((err) => notify.error("Could not load AI agents", err instanceof ApiError ? err.message : "Action failed."));
  }, []);

  async function act(action: () => Promise<McpSettings>, done: string) {
    setBusy(true);
    try {
      setData(await action());
      notify.success(done);
    } catch (err) {
      notify.error("Could not save", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setBusy(false);
    }
  }

  if (!data) return <p className="text-sm text-ink-muted">Loading…</p>;

  return (
    <div className="space-y-5">
      <div className={CARD}>
        <div className="flex items-start justify-between gap-4">
          <div>
            <h3 className="mb-1 text-sm font-semibold text-ink">Let AI agents read admin data</h3>
            <p className="text-theme-xs text-ink-muted">
              A super admin can connect an AI agent (the Claude app: Settings → Connectors → Add custom connector) to read sales,
              orders, suppliers, payments, accounting and health. Read-only: it can&apos;t change anything. Customer contact is
              always masked, and every call is logged for 90 days. Connecting asks you to sign in here and enter an
              authenticator code.
            </p>
          </div>
          <Switch
            checked={data.mcp_enabled}
            onChange={(on) => act(() => setMcpEnabled(on), on ? "AI agents switched on" : "AI agents switched off")}
            ariaLabel="Let AI agents read admin data"
            disabled={busy}
          />
        </div>
        <div className="mt-4">
          <p className="mb-1 text-theme-xs font-medium text-ink">Server address</p>
          <code className="block select-all rounded border border-border bg-subtle px-3 py-2 text-sm text-ink">{serverUrl}</code>
        </div>
      </div>

      <div className={CARD}>
        <h3 className="mb-3 text-sm font-semibold text-ink">Connected agents</h3>
        {data.agents.length === 0 ? (
          <p className="text-theme-xs text-ink-muted">No agent is connected.</p>
        ) : (
          <ul className="divide-y divide-border">
            {data.agents.map((a) => (
              <li key={a.client_id} className="flex items-center justify-between gap-4 py-3">
                <div>
                  <p className="text-sm font-medium text-ink">{a.name}</p>
                  <p className="text-theme-xs text-ink-muted">
                    Allowed {when(a.allowed_at)} · last call {when(a.last_call_at)} · {a.calls_90d} calls in 90 days
                  </p>
                </div>
                <Button type="button" variant="outlined" disabled={busy} onClick={() => act(() => revokeMcpAgent(a.client_id), `${a.name} disconnected`)}>
                  Revoke
                </Button>
              </li>
            ))}
          </ul>
        )}
      </div>
    </div>
  );
}
