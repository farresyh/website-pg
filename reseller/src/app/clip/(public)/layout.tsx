import ClipShell from "@/components/clip/ClipShell";

/** ADR-148 (PekanClip): the public pages (front page, sign-up and sign-in, Terms, Privacy). */
export default function ClipPublicLayout({ children }: { children: React.ReactNode }) {
  return <ClipShell>{children}</ClipShell>;
}
