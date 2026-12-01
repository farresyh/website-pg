import ClipAppShell from "@/components/clip/ClipAppShell";

/** ADR-148 (PekanClip): the signed-in clipper area, with its side menu. */
export default function ClipAppLayout({ children }: { children: React.ReactNode }) {
  return <ClipAppShell>{children}</ClipAppShell>;
}
