"use client";

import React from "react";
import PanelSidebar, { type PanelNavSection } from "@/layout/PanelSidebar";
import { useClientSession } from "@/hooks/useClientSession";
import { Grid2 as GridIcon } from "@primeicons/react/grid-2";
import { User as UserCircleIcon } from "@primeicons/react/user";
import { Dollar as DollarLineIcon } from "@primeicons/react/dollar";
import { Box as BoxLineIcon } from "@primeicons/react/box";
import { Pencil as PencilIcon } from "@primeicons/react/pencil";
import { List as ListIcon } from "@primeicons/react/list";
import { Image as ImageIcon } from "@primeicons/react/image";
import { Ban as BlockIcon } from "@primeicons/react/ban";
import { Cog as SettingsIcon } from "@primeicons/react/cog";
import { ChartLine as ChartLineIcon } from "@primeicons/react/chart-line";
import { ArrowCircleUp as TrendUpIcon } from "@primeicons/react/arrow-circle-up";
import { Tag as TagIcon } from "@primeicons/react/tag";
import { File as FileIcon } from "@primeicons/react/file";
import { Wallet as WalletIcon } from "@primeicons/react/wallet";

/**
 * Admin Panel nav. Items reflect only screens that actually exist —
 * see docs/prd.md §14 for what's built vs. still placeholder. Add an
 * entry here when its page is wired, not before. The rendering lives
 * in the shared PanelSidebar (also used by the Middleware Panel).
 *
 * ADR-104 Phase 4: the flat "Menu" section is split into 6 titled
 * sections (OVERVIEW/COMMERCE/CATALOG/CUSTOMERS/PARTNERS/SYSTEM),
 * matching the artifact's own sidebar grouping — every item keeps its
 * exact name/href/icon, this is presentational grouping only, no route
 * or permission change.
 */
const sections: PanelNavSection[] = [
  {
    title: "Overview",
    items: [
      { kind: "link", name: "Dashboard", href: "/admin", icon: <GridIcon /> },
      { kind: "link", name: "Reports", href: "/admin/reports", icon: <ChartLineIcon /> },
      { kind: "link", name: "Customer Analytics", href: "/admin/customer-analytics", icon: <TrendUpIcon /> },
    ],
  },
  {
    title: "Commerce",
    items: [
      { kind: "link", name: "Orders", href: "/admin/orders", icon: <ListIcon /> },
      { kind: "link", name: "Manual Queue", href: "/admin/manual-queue", icon: <ListIcon /> },
      { kind: "link", name: "Joki", href: "/admin/joki", icon: <TrendUpIcon /> },
      { kind: "link", name: "Withdrawals", href: "/admin/withdrawals", icon: <DollarLineIcon /> },
      { kind: "link", name: "Vouchers", href: "/admin/vouchers", icon: <BoxLineIcon /> },
      { kind: "link", name: "Balance", href: "/admin/balance", icon: <WalletIcon /> },
      {
        kind: "group",
        name: "Accounting",
        icon: <DollarLineIcon />,
        children: [
          { name: "Overview", href: "/admin/accounting" },
          { name: "Monthly Summary", href: "/admin/accounting/summary" },
          { name: "Envelope Ledger", href: "/admin/accounting/envelopes" },
          { name: "Supplier Funding", href: "/admin/accounting/suppliers" },
          { name: "Transaction Register", href: "/admin/accounting/transactions" },
          { name: "Payment Settlements", href: "/admin/accounting/settlements" },
          { name: "Chart of accounts", href: "/admin/accounting/chart-of-accounts" },
        ],
      },
    ],
  },
  {
    title: "Catalog",
    items: [
      { kind: "link", name: "Games & Packages", href: "/admin/games", icon: <PencilIcon /> },
      { kind: "link", name: "Hero Banner", href: "/admin/hero-slides", icon: <ImageIcon /> },
      { kind: "link", name: "Image Gallery", href: "/admin/gallery", icon: <ImageIcon /> },
    ],
  },
  {
    title: "Customers",
    items: [
      { kind: "link", name: "Membership", href: "/admin/membership", icon: <BoxLineIcon /> },
      // ADR-118 V15: KOL promo codes and their scorecard (super admin).
      { kind: "link", name: "Campaigns", href: "/admin/campaigns", icon: <TrendUpIcon /> },
      // ADR-148 W10: PekanClip has its own panel (review, clips, clippers, payouts).
      { kind: "link", name: "PekanClip", href: "/pekanclip", icon: <TagIcon /> },
      { kind: "link", name: "Reviews", href: "/admin/reviews", icon: <TagIcon /> },
      { kind: "link", name: "Blacklist", href: "/admin/blacklist", icon: <BlockIcon /> },
      // ADR-136 decision 10: what the support assistant may say, approved here.
      { kind: "link", name: "CS Knowledge", href: "/admin/cs-knowledge", icon: <FileIcon /> },
    ],
  },
  {
    title: "Partners",
    items: [
      { kind: "link", name: "Resellers", href: "/admin/resellers", icon: <DollarLineIcon /> },
      // ADR-139 decision 18: the milestone rebate's ladder and months.
      { kind: "link", name: "Reseller Rebate", href: "/admin/resellers/rebate", icon: <TrendUpIcon /> },
      // ADR-133 decision 6: the public reseller application with KYC.
      { kind: "link", name: "Applications", href: "/admin/applications", icon: <FileIcon /> },
      { kind: "link", name: "Affiliates", href: "/admin/affiliates", icon: <UserCircleIcon /> },
      // ADR-125 decision 60: manual suppliers as partners (WhatsApp group, SLA, on/off).
      { kind: "link", name: "Suppliers", href: "/admin/suppliers", icon: <BoxLineIcon /> },
    ],
  },
  {
    title: "System",
    items: [
      { kind: "link", name: "Admin Users", href: "/admin/users", icon: <UserCircleIcon /> },
      {
        // ADR-029 decision 10 — the one collapsible nav group.
        kind: "group",
        name: "SEO",
        icon: <GridIcon />,
        children: [
          { name: "Overview", href: "/admin/seo" },
          { name: "Global Settings", href: "/admin/seo/settings" },
          { name: "Meta Templates", href: "/admin/seo/templates" },
          { name: "Regions", href: "/admin/seo/regions" },
          { name: "Game SEO", href: "/admin/seo/games" },
          { name: "Redirects", href: "/admin/seo/redirects" },
          { name: "FAQ", href: "/admin/seo/faq" },
          { name: "Crawler", href: "/admin/seo/crawler" },
        ],
      },
      { kind: "link", name: "Settings", href: "/admin/settings", icon: <SettingsIcon /> },
    ],
  },
];

export default function AppSidebar() {
  // The Middleware Panel is super_admin only (its layout redirects anyone else), so only they see the way in.
  const session = useClientSession();
  const switchTo = session?.role === "super_admin" ? { name: "Middleware Panel", href: "/middleware" } : undefined;
  return <PanelSidebar homeHref="/admin" brandLabel="PekanGame Admin" shortLabel="PG" sections={sections} switchTo={switchTo} />;
}
