import { apiFetch } from "@/lib/api-client";

/** ADR-155: an AI agent allowed into the admin MCP server. */
export type McpAgent = {
  client_id: string;
  name: string;
  admin_user_id: number;
  allowed_at: string;
  last_call_at: string | null;
  calls_90d: number;
};

export type McpSettings = { mcp_enabled: boolean; agents: McpAgent[] };

export function getMcpSettings() {
  return apiFetch<McpSettings>("/api/settings/mcp");
}

/** Behind MFA step-up; api-client shows the prompt. */
export function setMcpEnabled(enabled: boolean) {
  return apiFetch<McpSettings>("/api/settings/mcp", { method: "PUT", body: { mcp_enabled: enabled } });
}

export function revokeMcpAgent(clientId: string) {
  return apiFetch<McpSettings>(`/api/settings/mcp/agents/${encodeURIComponent(clientId)}`, { method: "DELETE" });
}
