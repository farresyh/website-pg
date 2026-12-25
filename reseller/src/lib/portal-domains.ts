import { apiFetch } from "@/lib/api-client";

/**
 * ADR-060 PR-5 — the affiliate's branded-storefront custom domains.
 * Provider-opaque: the backend already sanitised every string, the UI
 * just renders `dns.cname_target` (a platform alias) and any extra
 * `verification` records. Never names a hosting provider.
 */
export type AffiliateDomainStatus = "pending" | "active" | "failed" | "suspended";

export interface AffiliateDomainRow {
  id: number;
  hostname: string;
  status: AffiliateDomainStatus;
  is_primary: boolean;
  /** ADR-060 second 2026-10-30 addendum: the domain this www address redirects to; null for an ordinary domain. */
  redirects_to: string | null;
  /** ADR-131: serves the store once Active, takes payments once PekanGame approves the domain. */
  payments_approved: boolean;
  verification: { type: string; domain: string; value: string }[];
  last_checked_at: string | null;
  verified_at: string | null;
  last_error: string | null;
}

export interface DomainsResponse {
  domains: AffiliateDomainRow[];
  max_domains: number;
  /** Domains the affiliate chose; the www redirects we add are not counted. */
  domains_used: number;
  writable: boolean;
  dns: { cname_target: string; apex_a_record: string };
}

export function getDomains(token: string) {
  return apiFetch<DomainsResponse>("/api/affiliate/domains", { token });
}

export type AddDomainResult = AffiliateDomainRow & {
  /** The www redirect added with it, or null; `www_error` says why when it could not be. */
  www: AffiliateDomainRow | null;
  www_error: string | null;
};

export function addDomain(token: string, hostname: string, withWww: boolean) {
  return apiFetch<AddDomainResult>("/api/affiliate/domains", {
    method: "POST",
    token,
    body: { hostname, with_www: withWww },
  });
}

/** Add, retry or convert the www redirect of one domain. */
export function addWwwRedirect(token: string, id: number) {
  return apiFetch<AffiliateDomainRow>(`/api/affiliate/domains/${id}/www`, { method: "POST", token });
}

export function recheckDomain(token: string, id: number) {
  return apiFetch<AffiliateDomainRow>(`/api/affiliate/domains/${id}/recheck`, {
    method: "POST",
    token,
  });
}

export function setPrimaryDomain(token: string, id: number) {
  return apiFetch<AffiliateDomainRow>(`/api/affiliate/domains/${id}/primary`, {
    method: "POST",
    token,
  });
}

export function removeDomain(token: string, id: number) {
  return apiFetch<void>(`/api/affiliate/domains/${id}`, { method: "DELETE", token });
}
