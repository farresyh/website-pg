"use client";

import { useEffect } from "react";
import { usePathname } from "next/navigation";
import { configureTracking, rememberClickIds, setTrackingRegion, track, type TrackingIds } from "@/lib/tracking/track";
import { splitRegionPath } from "@/lib/region";

/**
 * ADR-151 decision 2: loads the brand's tracking vendors (only those whose
 * ID the brand set) and owns the Meta / TikTok page view, sent on the first
 * load and on every client navigation. GA4 sends its own page views
 * (enhanced measurement history events), so it is not sent here.
 */
export default function Tracking({ ids, skipGa4Purchase }: { ids: TrackingIds; skipGa4Purchase: boolean }) {
  const pathname = usePathname();

  useEffect(() => {
    configureTracking(ids, { skipGa4Purchase, region: splitRegionPath(window.location.pathname).region });
  }, [ids, skipGa4Purchase]);

  useEffect(() => {
    // ADR-140 2026-12-17 addendum (2), decision 9: the region rides on every GA4 event.
    setTrackingRegion(splitRegionPath(pathname).region);
    rememberClickIds();
    track({ name: "page_view" });
  }, [pathname]);

  return null;
}
