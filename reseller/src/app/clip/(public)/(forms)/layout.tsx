/** ADR-148 (PekanClip): the sign-up, sign-in and legal pages sit in one centred column. */
export default function ClipFormsLayout({ children }: { children: React.ReactNode }) {
  return <div className="mx-auto w-full max-w-4xl px-4 py-8 sm:px-6 sm:py-10">{children}</div>;
}
