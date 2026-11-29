"use client";

import { useEffect } from "react";
import { usePathname } from "next/navigation";
import { configureTracking, track, type TrackingIds } from "@/lib/tracking/track";

/**
 * ADR-151 decision 2: loads the brand's tracking vendors (only those whose
 * ID the brand set) and owns the Meta / TikTok page view, sent on the first
 * load and on every client navigation. GA4 sends its own page views
 * (enhanced measurement history events), so it is not sent here.
 */
export default function Tracking({ ids }: { ids: TrackingIds }) {
  const pathname = usePathname();

  useEffect(() => {
    configureTracking(ids);
  }, [ids]);

  useEffect(() => {
    track({ name: "page_view" });
  }, [pathname]);

  return null;
}
