"use client";

/**
 * Purchase Balance's three tabs, each its own URL (ADR-131 2026-11-26
 * addendum, decision 1): Overview (the balance and Add Balance), Billing
 * (every payment and its receipt) and Activity (every movement). The
 * sidebar keeps one "Purchase Balance" item; `isActivePath` lights it on
 * every tab.
 */

import { usePathname, useRouter } from "next/navigation";
import { PageHeader } from "@/components/composites";
import { Tabs, TabsIndicator, TabsList, TabsTab } from "@/components/ui/tabs";

const TABS = [
  { value: "/balance", label: "Overview" },
  { value: "/balance/billing", label: "Billing" },
  { value: "/balance/activity", label: "Activity" },
];

export default function BalanceLayout({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const router = useRouter();
  const current = TABS.find((tab) => tab.value !== "/balance" && pathname.startsWith(tab.value))?.value ?? "/balance";

  return (
    <div>
      <PageHeader title="Purchase Balance" subtitle="Your prepaid balance for PekanGame orders. Every API and bot order is paid from it, and a refund for a failed order comes back to it." />
      <Tabs value={current} onValueChange={(e) => router.push(e.value as string)} className="mb-5">
        <TabsList>
          {TABS.map((tab) => (
            <TabsTab key={tab.value} value={tab.value}>
              {tab.label}
            </TabsTab>
          ))}
          <TabsIndicator />
        </TabsList>
      </Tabs>
      {children}
    </div>
  );
}
