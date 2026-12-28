import type { Metadata, ResolvingMetadata } from "next";
import { notFound } from "next/navigation";
import type { ReactNode } from "react";
import RegionLink from "@/components/RegionLink";
import SiteFooter from "@/components/layout/SiteFooter";
import { documentCopy, FAQ, MALAY, ORDER_WAYS, STEPS } from "@/components/partnership/copy";
import Button from "@/components/ui/Button";
import Card from "@/components/ui/Card";
import FaqList from "@/components/ui/FaqList";
import { getBranding } from "@/lib/branding";
import { formatMoney } from "@/lib/money";
import { CLOSED_PAGE_META, pageMeta } from "@/lib/page-meta";
import { getPartnership } from "@/lib/partnership";
import { canonicalMetadata } from "@/lib/seo";
import { supportChatHref, withPrefill } from "@/lib/whatsapp";

export async function generateMetadata(_props: unknown, parent: ResolvingMetadata): Promise<Metadata> {
  const branding = await getBranding();
  if (!branding.capabilities.partnership) return CLOSED_PAGE_META;
  return {
    ...(await canonicalMetadata("/partnership", parent, null, ["MY"])),
    ...pageMeta("partnership", branding.storeName, branding.region.code),
  };
}

const LINK = "font-semibold text-primary-on-surface underline underline-offset-2";

function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="mt-12 lg:mt-16">
      <h2 className="font-display text-xl font-bold uppercase tracking-tight text-on-surface lg:text-headline-md">{title}</h2>
      <div className="mt-4">{children}</div>
    </section>
  );
}

function Documents({ who, kinds }: { who: string; kinds: string[] }) {
  return (
    <Card tier="flat" className="p-5">
      <h3 className="font-display text-base font-bold text-on-surface">{who}</h3>
      <ul className="mt-3 space-y-3">
        {kinds.map(documentCopy).map(({ title, hint }) => (
          <li key={title} className="text-sm leading-relaxed">
            <span className="font-semibold text-on-surface">{title}</span>
            {hint && <span className="block text-on-surface-variant">{hint}</span>}
          </li>
        ))}
      </ul>
    </Card>
  );
}

/**
 * ADR-133 2026-12-28 addendum: what a reseller gets and how to join, on the
 * primary brand only. The documents come before the sign-up button on purpose:
 * people who met them inside the form stopped there. With sign-ups closed the
 * page stays and says so.
 */
export default async function PartnershipPage() {
  const [branding, partnership] = await Promise.all([getBranding(), getPartnership()]);
  if (!branding.capabilities.partnership || partnership === null) notFound();

  const { tiers, documents, applyUrl, loginUrl } = partnership;
  const chat = supportChatHref(branding);
  const chatHref = chat && withPrefill(chat, `Hi ${branding.storeName}, I have a question about becoming a reseller.`);
  const lowest = Math.min(...tiers.map((tier) => tier.firstTopupSen));

  const join = applyUrl ? (
    <Button href={applyUrl}>Create your account</Button>
  ) : (
    <p className="rounded-md border-2 border-ink bg-surface-container px-4 py-3 text-sm font-semibold text-on-surface">
      Sign-ups are closed right now.{" "}
      {chatHref && (
        <a href={chatHref} target="_blank" rel="noopener noreferrer" className={LINK}>
          Ask us when they open
        </a>
      )}
    </p>
  );

  return (
    <>
      <main className="pb-nav lg:pb-0">
        <div className="mx-auto max-w-[1100px] px-4 py-10 lg:py-16">
          <div className="grid items-start gap-8 lg:grid-cols-[1.2fr_1fr] lg:gap-10">
            <div>
              <h1 className="font-display text-3xl font-bold tracking-tight text-on-surface lg:text-5xl">Game top up reseller program in Malaysia</h1>
              <p className="mt-4 max-w-[52ch] text-base leading-relaxed text-on-surface-variant">
                Sell game top ups at your own price. Buy from {branding.storeName} at reseller prices and keep your margin. Start with{" "}
                {formatMoney(lowest, "MYR")}, and all of it becomes your balance for orders.
              </p>
              <div className="mt-6">{join}</div>
              <p className="mt-4 text-sm text-on-surface-variant">
                Already a reseller?{" "}
                <a href={loginUrl} className={LINK}>
                  Sign in
                </a>
              </p>
            </div>

            <Card className="overflow-hidden">
              <h2 className="border-b-2 border-ink bg-surface-container-highest px-5 py-3 font-display text-base font-bold text-on-surface">
                Your first payment
              </h2>
              <ul>
                {tiers.map((tier) => (
                  <li key={tier.id} className="flex items-baseline justify-between gap-4 border-t border-ink/10 px-5 py-4 first:border-t-0">
                    <span className="font-display text-base font-bold text-on-surface">{tier.name}</span>
                    <span className="font-mono text-price font-bold text-on-surface">{formatMoney(tier.firstTopupSen, "MYR")}</span>
                  </li>
                ))}
              </ul>
              <p className="border-t-2 border-ink px-5 py-4 text-sm leading-relaxed text-on-surface-variant">
                Added to your balance in full. A bigger first payment gives you lower prices on every order. No joining fee and no monthly fee.
              </p>
            </Card>
          </div>

          <Section title="Three ways to order">
            <div className="grid gap-x-8 gap-y-5 sm:grid-cols-3">
              {ORDER_WAYS.map(({ title, body }) => (
                <div key={title} className="border-t-2 border-ink pt-3">
                  <h3 className="font-display text-base font-bold text-on-surface">{title}</h3>
                  <p className="mt-1 text-sm leading-relaxed text-on-surface-variant">{body}</p>
                </div>
              ))}
            </div>
            <p className="mt-4 max-w-[70ch] text-sm leading-relaxed text-on-surface-variant">All three use the same balance and the same prices.{" "}
              {branding.capabilities.priceList && (
                <RegionLink href="/price-list" className={LINK}>
                  See the reseller price list
                </RegionLink>
              )}
            </p>
          </Section>

          <Section title="Have these ready">
            <p className="max-w-[70ch] text-sm leading-relaxed text-on-surface-variant">
              Sign-up asks for these documents before you pay. With them ready, you can finish in one go. If not, sign in later to carry on.
            </p>
            <div className="mt-4 grid gap-4 sm:grid-cols-2">
              <Documents who="As an individual" kinds={documents.individual} />
              <Documents who="As a company" kinds={documents.company} />
            </div>
          </Section>

          <Section title="How to join">
            <ol className="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
              {STEPS.map(({ title, body }, i) => (
                <li key={title}>
                  <span className="flex size-8 items-center justify-center rounded-md border-2 border-ink bg-secondary-container font-mono text-sm font-bold text-on-secondary-container">
                    {i + 1}
                  </span>
                  <h3 className="mt-3 font-display text-base font-bold text-on-surface">{title}</h3>
                  <p className="mt-1 text-sm leading-relaxed text-on-surface-variant">{body}</p>
                </li>
              ))}
            </ol>
            <div className="mt-6">{join}</div>
          </Section>

          <div lang="ms">
            <Section title={MALAY.title}>
              <div className="max-w-[70ch] space-y-3 text-sm leading-relaxed text-on-surface-variant">
                {MALAY.body.map((paragraph) => (
                  <p key={paragraph}>{paragraph}</p>
                ))}
                <h3 className="pt-2 font-display text-base font-bold text-on-surface">{MALAY.question}</h3>
                <p>{MALAY.answer}</p>
              </div>
            </Section>
          </div>

          <FaqList items={FAQ} />

          {chatHref && (
            <p className="mt-8 max-w-[70ch] text-sm leading-relaxed text-on-surface-variant">
              Something else, or want your own top-up store under your brand?{" "}
              <a href={chatHref} target="_blank" rel="noopener noreferrer" className={LINK}>
                Message us on WhatsApp
              </a>
            </p>
          )}
        </div>
      </main>
      <SiteFooter />
    </>
  );
}
