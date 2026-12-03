"use client";

import React from "react";
import PekanClipSidebar from "@/layout/PekanClipSidebar";
import PanelShell from "@/layout/PanelShell";

/**
 * ADR-148 W10: the PekanClip panel, on the Middleware Panel's chrome. Any admin may enter;
 * Laravel enforces each action's role (super admin for money and account actions and settings).
 */
export default function PekanClipLayout({ children }: { children: React.ReactNode }) {
  return (
    <PanelShell sidebar={<PekanClipSidebar />} headerTitle="PekanClip Panel">
      {children}
    </PanelShell>
  );
}
