"use client";

/**
 * ADR-028 + its 2026-08-22 addendum: one component per section, kept out
 * of this file. Four tabs by who a setting affects (2026-12-07): the store
 * itself, customers and their orders, resellers, and pricing.
 */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { getSettings, type SettingsIndexResponse } from "@/lib/settings";
import { Tabs, TabsIndicator, TabsList, TabsPanel, TabsPanels, TabsTab } from "@/components/ui/tabs";
import StoreBrandingSection from "@/components/settings/StoreBrandingSection";
import FooterSettingsSection from "@/components/settings/FooterSettingsSection";
import CompanyDetailsSection from "@/components/settings/CompanyDetailsSection";
import PlatformSettingsSection from "@/components/settings/PlatformSettingsSection";
import CustomerLoginPolicySection from "@/components/settings/CustomerLoginPolicySection";
import AlertEmailsSection from "@/components/settings/AlertEmailsSection";
import PurchaseBalanceSection from "@/components/settings/PurchaseBalanceSection";
import PortalOrderingSection from "@/components/settings/PortalOrderingSection";
import ResellerInactivitySection from "@/components/settings/ResellerInactivitySection";
import BulkMarkupSection from "@/components/settings/BulkMarkupSection";
import NightMarketSection from "@/components/settings/NightMarketSection";
import McpSection from "@/components/settings/McpSection";

const TABS = [
  { key: "store", label: "Store" },
  { key: "customers", label: "Customers & orders" },
  { key: "resellers", label: "Resellers" },
  { key: "pricing", label: "Pricing" },
  { key: "agents", label: "AI agents" },
] as const;
type Tab = (typeof TABS)[number]["key"];

export default function SettingsPage() {
  const router = useRouter();
  const session = useClientSession();
  const [data, setData] = useState<SettingsIndexResponse | null>(null);
  const [error, setError] = useState<string | null>(null);
  // A link elsewhere in the admin can open one tab: /admin/settings?tab=resellers. The tabs render
  // only after the client fetch, so reading the URL here never mismatches the server render.
  const [tab, setTab] = useState<Tab>(() => {
    const asked = typeof window === "undefined" ? null : new URLSearchParams(window.location.search).get("tab");
    return TABS.find((t) => t.key === asked)?.key ?? "store";
  });

  function refresh() {
    return getSettings()
      .then(setData)
      .catch((err: unknown) => {
        setError(err instanceof ApiError ? err.message : "Could not load settings.");
      });
  }

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    refresh();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  if (error) {
    return <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>;
  }

  if (!session || !data) {
    return <p className="text-sm text-ink-muted">Loading…</p>;
  }

  const saved = () => refresh();

  return (
    <div>
      <div className="mb-5">
        <h1 className="text-page-title font-semibold tracking-tight text-ink">Settings</h1>
        <p className="mt-1 text-theme-sm text-ink-muted">Platform-wide configuration, edited here instead of hardcoded.</p>
      </div>

      <Tabs value={tab} onValueChange={(e) => setTab(e.value as Tab)}>
        <TabsList>
          {TABS.map((t) => (
            <TabsTab key={t.key} value={t.key}>
              {t.label}
            </TabsTab>
          ))}
          <TabsIndicator />
        </TabsList>
        <TabsPanels>
          <TabsPanel value="store">
            <div className="space-y-5">
              <StoreBrandingSection branding={data.branding} onSaved={saved} />
              <FooterSettingsSection footer={data.footer} storeName={data.branding.store_name} onSaved={saved} />
              <CompanyDetailsSection platform={data.platform} onSaved={saved} />
              <AlertEmailsSection platform={data.platform} onSaved={saved} />
            </div>
          </TabsPanel>
          <TabsPanel value="customers">
            <div className="space-y-5">
              <PlatformSettingsSection platform={data.platform} onSaved={saved} />
              <CustomerLoginPolicySection platform={data.platform} onSaved={saved} />
            </div>
          </TabsPanel>
          <TabsPanel value="resellers">
            <div className="space-y-5">
              <PurchaseBalanceSection platform={data.platform} paymentMethods={data.payment_methods} onSaved={saved} />
              <PortalOrderingSection platform={data.platform} onSaved={saved} />
              <ResellerInactivitySection platform={data.platform} onSaved={saved} />
            </div>
          </TabsPanel>
          <TabsPanel value="pricing">
            <div className="space-y-5">
              <BulkMarkupSection />
              <NightMarketSection platform={data.platform} onSaved={saved} />
            </div>
          </TabsPanel>
          <TabsPanel value="agents">
            <McpSection />
          </TabsPanel>
        </TabsPanels>
      </Tabs>
    </div>
  );
}
