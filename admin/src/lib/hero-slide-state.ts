interface Schedule {
  is_active: boolean;
  starts_at: string | null;
  ends_at: string | null;
}

/** What a customer sees of a banner at `now`: the switch and the schedule together (the backend's `HeroSlide::scopeLive`). */
export function heroSlideState(slide: Schedule, now: Date): { severity: string; label: string } {
  if (!slide.is_active) return { severity: "secondary", label: "Hidden" };
  if (slide.ends_at && new Date(slide.ends_at) < now) return { severity: "secondary", label: "Ended" };
  if (slide.starts_at && new Date(slide.starts_at) > now) return { severity: "info", label: "Scheduled" };
  return { severity: "success", label: "Live" };
}
