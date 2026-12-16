import RegionLink from "@/components/RegionLink";
import { FacebookIcon, InstagramIcon, TikTokIcon, YouTubeIcon, WhatsAppIcon } from "@/components/icons/SocialIcons";
import Logo from "@/components/ui/Logo";
import { getBranding } from "@/lib/branding";
import { listPaymentChannels } from "@/lib/payment-methods";
import { GroupMarks, groupChannels, SecurePaymentNote } from "@/components/payment/PaymentMarks";

const SOCIAL_ICONS = [
  { key: "facebook", label: "Facebook", Icon: FacebookIcon },
  { key: "instagram", label: "Instagram", Icon: InstagramIcon },
  { key: "tiktok", label: "TikTok", Icon: TikTokIcon },
  { key: "youtube", label: "YouTube", Icon: YouTubeIcon },
  { key: "whatsapp", label: "WhatsApp", Icon: WhatsAppIcon },
] as const;

/**
 * ADR-028 + its 2026-08-22 addendum — real branding/footer-games/legal
 * links replace the old hardcoded FOOTER_COLUMNS/SOCIAL_LINKS/Products
 * list. An async Server Component (not a page-level export) rendering
 * its own data is simpler here than prop-drilling branding through
 * every one of this component's 4 call sites.
 *
 * ADR-022 multi-gateway review addendum, decisions 11–12: the active
 * payment methods' own marks (from listPaymentChannels, the checkout's
 * catalog) and a secure-payment note naming no processor.
 */
export default async function SiteFooter() {
  const [branding, channels] = await Promise.all([getBranding(), listPaymentChannels()]);
  const groups = groupChannels(channels);
  const currentYear = new Date().getFullYear();
  // The WhatsApp icon is the brand's own link as configured (a Channel or a
  // wa.me link), shown only when set; support chats go through `supportHref`
  // (ADR-116 2026-11-26 addendum).
  const socialLinks = branding.socialLinks;

  return (
    <footer className="pb-nav border-t-2 border-ink bg-surface-container-highest pt-9 lg:pt-12 lg:pb-6">
      <div className="mx-auto max-w-[1200px] px-4">
        <div className="mb-8 grid gap-8 lg:grid-cols-[1.4fr_1fr_1fr_1fr]">
          <div>
            <RegionLink href="/" className="flex items-center gap-2">
              <Logo maxHeight={36} maxWidth={140} src={branding.logoUrl} alt={branding.storeName} />
              <span className="font-display text-lg font-bold tracking-tight">{branding.storeName}</span>
            </RegionLink>
            {branding.description && (
              <p className="mt-2.5 max-w-[320px] text-sm leading-relaxed text-on-surface-variant">{branding.description}</p>
            )}
            <div className="mt-4 flex gap-2.5">
              {SOCIAL_ICONS.map(
                ({ key, label, Icon }) =>
                  socialLinks[key] && (
                    <a
                      key={key}
                      href={socialLinks[key]}
                      aria-label={label}
                      className="flex h-11 w-11 items-center justify-center rounded-md border-2 border-ink bg-surface-container-lowest text-on-surface neo-sm hover:bg-surface-container-low"
                    >
                      <Icon size={16} />
                    </a>
                  ),
              )}
            </div>
          </div>

          {branding.footerGames.length > 0 && (
            <div>
              <h5 className="mb-3.5 font-display text-[12.5px] font-bold uppercase tracking-wide text-primary-on-surface">Top Up Games</h5>
              <ul className="space-y-2.5 text-sm text-on-surface-variant">
                {branding.footerGames.map((game) => (
                  <li key={game.id}>
                    <RegionLink href={`/order/${game.slug}`} className="hover:text-primary-on-surface">
                      {game.name}
                    </RegionLink>
                  </li>
                ))}
              </ul>
            </div>
          )}

          <div>
            <h5 className="mb-3.5 font-display text-[12.5px] font-bold uppercase tracking-wide text-primary-on-surface">Company</h5>
            <ul className="space-y-2.5 text-sm text-on-surface-variant">
              <li>
                <RegionLink href="/about-us" className="hover:text-primary-on-surface">About Us</RegionLink>
              </li>
              <li>
                <RegionLink href="/terms" className="hover:text-primary-on-surface">Terms &amp; Conditions</RegionLink>
              </li>
              <li>
                <RegionLink href="/refund-policy" className="hover:text-primary-on-surface">Refund Policy</RegionLink>
              </li>
              <li>
                <RegionLink href="/privacy" className="hover:text-primary-on-surface">Privacy Policy</RegionLink>
              </li>
              {/* ADR-148 SEO/GEO addendum G8: the domain is fixed by TikTok's consent (G1). */}
              {branding.capabilities.pekanclip && (
                <li>
                  <a href="https://clippers.pekangame.com" className="hover:text-primary-on-surface">PekanClip: get paid to clip</a>
                </li>
              )}
              {/* Founder feedback 2026-09-13: hidden from footer nav for
                  now — the page itself (ADR-091) stays fully live and
                  reachable at /price-list directly, this only removes
                  the on-site discovery link. Re-add by restoring this
                  <li> (and the resellerPriceListEnabled/getResellerPriceList
                  fetch this file used to carry) if the founder wants it
                  back in nav. */}
            </ul>
          </div>

          <div>
            <h5 className="mb-3.5 font-display text-[12.5px] font-bold uppercase tracking-wide text-primary-on-surface">Support</h5>
            <ul className="space-y-2.5 text-sm text-on-surface-variant">
              {branding.supportEmail && <li>{branding.supportEmail}</li>}
              {branding.supportPhone && <li>{branding.supportPhone}</li>}
              <li>
                <RegionLink href="/track-order" className="hover:text-primary-on-surface">Track Order</RegionLink>
              </li>
              {branding.capabilities.checkId && (
                <li>
                  <RegionLink href="/check-id" className="hover:text-primary-on-surface">Game ID Checker</RegionLink>
                </li>
              )}
            </ul>
          </div>
        </div>

        <div className="mb-5 border-t-2 border-ink pt-5">
          <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
            {groups.length > 0 && (
              <div>
                <p className="mb-2.5 font-display text-[11px] font-bold uppercase tracking-wide text-on-surface-variant">
                  Payment Methods
                </p>
                <div className="flex flex-wrap items-center gap-2.5">
                  {groups.map((group) => (
                    <div
                      key={group.key}
                      title={group.label}
                      className="flex h-9 items-center justify-center gap-1.5 rounded-md border-2 border-ink bg-white px-2.5 py-1 neo-sm"
                    >
                      <GroupMarks group={group} className={group.key === "fpx" ? "h-5 w-auto" : "h-7 w-auto"} />
                    </div>
                  ))}
                </div>
              </div>
            )}
            <SecurePaymentNote className="lg:max-w-sm" />
          </div>
        </div>

        <div className="flex flex-col gap-2 border-t-2 border-ink pt-5 text-xs text-on-surface-variant lg:flex-row lg:items-center lg:justify-between">
          <span>{branding.footerText ?? `© ${currentYear} ${branding.storeName}. All Rights Reserved.`}</span>
          <span>Made for Gamers, By Gamers.</span>
        </div>
      </div>
    </footer>
  );
}
