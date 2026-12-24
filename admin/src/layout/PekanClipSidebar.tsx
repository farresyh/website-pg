"use client";

import { useEffect, useState } from "react";
import PanelSidebar, { type PanelNavSection } from "@/layout/PanelSidebar";
import { useClientSession } from "@/hooks/useClientSession";
import { CLIP_QUEUE_CHANGED, listClipQueue } from "@/lib/clips";
import { CheckSquare as ReviewIcon } from "@primeicons/react/check-square";
import { Video as ClipsIcon } from "@primeicons/react/video";
import { Users as UsersIcon } from "@primeicons/react/users";
import { Wallet as WalletIcon } from "@primeicons/react/wallet";
import { Cog as SettingsIcon } from "@primeicons/react/cog";

/**
 * ADR-148 W10: the PekanClip panel's nav. Everything about PekanClip's daily work lives here;
 * a campaign's clip terms stay on its PekanGame campaign page, and the money lands in
 * Accounting. Settings is super admin (the API refuses anyone else), so only they see it.
 */
export default function PekanClipSidebar() {
  const session = useClientSession();
  const waiting = useClipsWaiting(session !== null);
  const sections: PanelNavSection[] = [
    {
      title: "PekanClip",
      items: [
        { kind: "link", name: "Review", href: "/pekanclip", icon: <ReviewIcon />, count: waiting },
        { kind: "link", name: "Clips", href: "/pekanclip/clips", icon: <ClipsIcon /> },
        { kind: "link", name: "Clippers", href: "/pekanclip/clippers", icon: <UsersIcon /> },
        { kind: "link", name: "Payouts", href: "/pekanclip/payouts", icon: <WalletIcon /> },
        ...(session?.role === "super_admin" ? [{ kind: "link" as const, name: "Settings", href: "/pekanclip/settings", icon: <SettingsIcon /> }] : []),
      ],
    },
  ];

  return <PanelSidebar homeHref="/pekanclip" brandLabel="PekanClip Panel" shortLabel="PC" sections={sections} switchTo={{ name: "Admin Panel", href: "/admin" }} />;
}

/** The review queue's total: on load, every minute (as the Dashboard's strip), and after a decision made here. */
function useClipsWaiting(signedIn: boolean): number {
  const [waiting, setWaiting] = useState(0);

  useEffect(() => {
    if (!signedIn) return;
    // A failed read keeps the last count: the Review page itself reports the error.
    const read = () => void listClipQueue().then((q) => setWaiting(q.meta.total)).catch(() => {});
    read();
    const timer = setInterval(read, 60_000);
    window.addEventListener(CLIP_QUEUE_CHANGED, read);
    return () => {
      clearInterval(timer);
      window.removeEventListener(CLIP_QUEUE_CHANGED, read);
    };
  }, [signedIn]);

  return waiting;
}
