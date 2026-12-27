"use client";

import type { ReactNode } from "react";
import { useRouter } from "next/navigation";
import { Tabs, TabsIndicator, TabsList, TabsTab } from "@/components/ui/tabs";

const TABS = [
  { key: "kol", label: "KOL", href: "/admin/campaigns" },
  { key: "events", label: "Event promos", href: "/admin/campaigns/events" },
] as const;

/**
 * ADR-158 decision 22: the Campaigns page's two kinds, each on its own route.
 * A KOL is judged on new customers and fees, an event on budget and profit.
 */
export default function CampaignsHeader({ tab, subtitle, action }: { tab: (typeof TABS)[number]["key"]; subtitle: string; action: ReactNode }) {
  const router = useRouter();

  return (
    <div className="mb-5">
      <div className="mb-3 flex flex-wrap items-start justify-between gap-4">
        <div>
          <h1 className="text-page-title font-semibold tracking-tight text-ink">Campaigns</h1>
          <p className="mt-1 text-theme-sm text-ink-muted">{subtitle}</p>
        </div>
        {action}
      </div>
      <Tabs value={tab} onValueChange={(e) => router.push(TABS.find((t) => t.key === e.value)?.href ?? TABS[0].href)}>
        <TabsList>
          {TABS.map((t) => (
            <TabsTab key={t.key} value={t.key}>
              {t.label}
            </TabsTab>
          ))}
          <TabsIndicator />
        </TabsList>
      </Tabs>
    </div>
  );
}
