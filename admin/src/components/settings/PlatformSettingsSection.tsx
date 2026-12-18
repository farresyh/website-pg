"use client";

import { useState } from "react";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { updatePlatformSettings, type PlatformSettings } from "@/lib/settings";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";

export default function PlatformSettingsSection({
  platform,
  onSaved,
}: {
  platform: PlatformSettings;
  onSaved: () => void;
}) {
  const [vipThresholdRm, setVipThresholdRm] = useState(String(platform.vip_spend_threshold_sen / 100));
  const [maintenanceMode, setMaintenanceMode] = useState(platform.maintenance_mode);
  const [maintenanceMessage, setMaintenanceMessage] = useState(platform.maintenance_message ?? "");
  const [whatsappEnabled, setWhatsappEnabled] = useState(platform.whatsapp_notifications_enabled);
  const [receiptEmail, setReceiptEmail] = useState(platform.payment_receipt_email_enabled);
  const [plunkFirst, setPlunkFirst] = useState(platform.email_plunk_enabled);
  const [buyerPromo, setBuyerPromo] = useState(platform.buyer_promo_enabled);
  const [buyerPromoWhatsapp, setBuyerPromoWhatsapp] = useState(platform.buyer_promo_whatsapp_enabled);
  const [minSavingRm, setMinSavingRm] = useState(String(platform.buyer_promo_min_saving_sen / 100));
  const [optInCheckout, setOptInCheckout] = useState(platform.opt_in_checkout_on_order_message);
  const [memberReminders, setMemberReminders] = useState(platform.membership_whatsapp_reminders_enabled);
  const [deliveryEstimate, setDeliveryEstimate] = useState(platform.delivery_estimate);
  const [supportHours, setSupportHours] = useState(platform.support_hours ?? "");
  const [tickerEnabled, setTickerEnabled] = useState(platform.recent_purchases_ticker_enabled);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function handleSave() {
    if (deliveryEstimate.trim() === "") {
      setError("Enter the typical delivery time.");
      return;
    }
    const vipThresholdSen = Math.round(parseFloat(vipThresholdRm) * 100);
    if (!Number.isFinite(vipThresholdSen) || vipThresholdSen < 0) {
      setError("Enter a valid VIP spend threshold.");
      return;
    }

    const minSavingSen = Math.round(parseFloat(minSavingRm) * 100);
    if (!Number.isFinite(minSavingSen) || minSavingSen < 1) {
      setError("Enter a minimum saving of at least RM0.01.");
      return;
    }

    setSaving(true);
    try {
      await updatePlatformSettings({
        maintenance_mode: maintenanceMode,
        maintenance_message: maintenanceMessage || null,
        vip_spend_threshold_sen: vipThresholdSen,
        whatsapp_notifications_enabled: whatsappEnabled,
        payment_receipt_email_enabled: receiptEmail,
        email_plunk_enabled: plunkFirst,
        buyer_promo_enabled: buyerPromo,
        buyer_promo_whatsapp_enabled: buyerPromoWhatsapp,
        buyer_promo_min_saving_sen: minSavingSen,
        opt_in_checkout_on_order_message: optInCheckout,
        membership_whatsapp_reminders_enabled: memberReminders,
        delivery_estimate: deliveryEstimate.trim(),
        support_hours: supportHours.trim() || null,
        recent_purchases_ticker_enabled: tickerEnabled,
      });
      notify.success("Platform settings saved");
      onSaved();
    } catch (err) {
      notify.error("Could not save platform settings", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="space-y-5">
      {error && (
        <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <Label htmlFor="currency">Currency</Label>
            <Input id="currency" value={platform.currency} disabled />
            <p className="mt-1 text-theme-xs text-ink-muted">Multi-currency is Phase 2 — locked to MYR for now.</p>
          </div>
          <div>
            <Label htmlFor="payment_channels">Payment channels &amp; fees</Label>
            <Input id="payment_channels" value="Managed in Payment Methods" disabled />
            <p className="mt-1 text-theme-xs text-ink-muted">Stays at /middleware/payment-methods — not moved here.</p>
          </div>
          <div>
            <Label htmlFor="vip_spend_threshold">VIP spend threshold (RM)</Label>
            <Input id="vip_spend_threshold" value={vipThresholdRm} onChange={(e) => setVipThresholdRm(e.target.value)} placeholder="5000" />
            <p className="mt-1 text-theme-xs text-ink-muted">Lifetime spend a customer needs to be tagged VIP in Customer Analytics (ADR-049).</p>
          </div>
        </div>
      </div>

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <h3 className="mb-1 text-sm font-semibold text-ink">Storefront facts</h3>
        <p className="mb-3 text-theme-xs text-ink-muted">
          Every brand&apos;s home page states these, so keep them true. They cannot name PekanGame: other brands show them too.
        </p>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <Label htmlFor="delivery_estimate">Typical delivery time</Label>
            <Input
              id="delivery_estimate"
              value={deliveryEstimate}
              onChange={(e) => setDeliveryEstimate(e.target.value)}
              maxLength={120}
              placeholder="Average delivery: 1–5 minutes"
            />
            <p className="mt-1 text-theme-xs text-ink-muted">
              Shown on the home page, and on any game without its own delivery text. A slower game sets its own in Games.
            </p>
          </div>
          <div>
            <Label htmlFor="support_hours">WhatsApp support hours</Label>
            <Input
              id="support_hours"
              value={supportHours}
              onChange={(e) => setSupportHours(e.target.value)}
              maxLength={60}
              placeholder="11am – 2am daily"
            />
            <p className="mt-1 text-theme-xs text-ink-muted">Leave empty to show &quot;WhatsApp Support&quot; with no hours.</p>
          </div>
        </div>
        <div className="mt-4 flex items-center justify-between gap-4 border-t border-border pt-4">
          <div>
            <h4 className="text-sm font-medium text-ink">Recent purchases ticker</h4>
            <p className="text-theme-xs text-ink-muted">
              Scrolls each brand&apos;s 10 latest delivered orders under the mobile banner: game, package and how long ago. No customer
              details, reseller or test orders. Hidden on a brand with no delivered order yet.
            </p>
          </div>
          <Switch checked={tickerEnabled} onChange={setTickerEnabled} />
        </div>
      </div>

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <div className="flex items-center justify-between">
          <div>
            <h3 className="text-sm font-semibold text-ink">Maintenance mode</h3>
            <p className="text-theme-xs text-ink-muted">Blocks new checkouts only — browsing and order tracking stay live.</p>
          </div>
          <Switch checked={maintenanceMode} onChange={setMaintenanceMode} />
        </div>
        {maintenanceMode && (
          <div className="mt-4">
            <Label htmlFor="maintenance_message">Message shown to customers</Label>
            <Textarea
              id="maintenance_message"
              value={maintenanceMessage}
              onChange={(e) => setMaintenanceMessage(e.target.value)}
              rows={2}
              placeholder="The store is temporarily unavailable for maintenance. Please try again shortly."
            />
          </div>
        )}
      </div>

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <div className="flex items-center justify-between gap-4">
          <div>
            <h3 className="text-sm font-semibold text-ink">Order payment receipt email</h3>
            <p className="text-theme-xs text-ink-muted">
              Emails every storefront buyer a receipt in their brand&apos;s name when an order is paid, on any payment method, a voucher
              full cover included. Reseller wallet, test and Membership payments are left out. Turning it on sends nothing for orders
              already paid. Once one real receipt has arrived, turn off CHIP&apos;s own &quot;Notify customers about successful
              payments&quot;.
            </p>
          </div>
          <Switch checked={receiptEmail} onChange={setReceiptEmail} />
        </div>
      </div>

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <div className="flex items-center justify-between gap-4">
          <div>
            <h3 className="text-sm font-semibold text-ink">Send email through Plunk first</h3>
            <p className="text-theme-xs text-ink-muted">
              Every email goes through Plunk, and through Resend when Plunk fails. After an account or connection failure Plunk is
              skipped for 10 minutes and every admin gets one alert. Turn off to send through Resend only (Free plan: 100 emails a
              day).
            </p>
          </div>
          <Switch checked={plunkFirst} onChange={setPlunkFirst} />
        </div>
      </div>

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <div className="flex items-center justify-between gap-4">
          <div>
            <h3 className="text-sm font-semibold text-ink">Membership and Night Market to buyers</h3>
            <p className="text-theme-xs text-ink-muted">
              On an owned brand, a buyer who paid the normal price sees what a top-tier member would have paid for that order, and
              when Night Market opens: a card on the order status page once delivered, and one line in the payment receipt email.
              Only the saving is shown, never cost or margin.
            </p>
          </div>
          <Switch checked={buyerPromo} onChange={setBuyerPromo} />
        </div>
        <div className="mt-4 grid grid-cols-1 gap-4 border-t border-border pt-4 sm:grid-cols-2">
          <div>
            <Label htmlFor="buyer_promo_min_saving">Show this order&apos;s saving from (RM)</Label>
            <Input id="buyer_promo_min_saving" value={minSavingRm} onChange={(e) => setMinSavingRm(e.target.value)} placeholder="2.00" />
            <p className="mt-1 text-theme-xs text-ink-muted">
              Below it, the card says what members save on a typical top-up instead, and the receipt line points to Night Market.
            </p>
          </div>
        </div>
        <div className="mt-4 flex items-center justify-between gap-4 border-t border-border pt-4">
          <div>
            <h4 className="text-sm font-medium text-ink">Also in the WhatsApp receipt</h4>
            <p className="text-theme-xs text-ink-muted">
              Adds the same line to the delivered receipt on WhatsApp (opted-in numbers only), never to a reply about an order. Turn
              off at once if customers start reporting the number.
            </p>
          </div>
          <Switch checked={buyerPromoWhatsapp} onChange={setBuyerPromoWhatsapp} />
        </div>
      </div>

      <div className="rounded-lg border border-border bg-surface shadow-xs p-5">
        <div className="flex items-center justify-between">
          <div>
            <h3 className="text-sm font-semibold text-ink">Customer WhatsApp notifications</h3>
            <p className="text-theme-xs text-ink-muted">
              Sends voucher codes, and receipts to customers who opted in, from the customer-support WhatsApp number. Turn off to stop all sends at once.
            </p>
          </div>
          <Switch checked={whatsappEnabled} onChange={setWhatsappEnabled} />
        </div>
        <div className="mt-4 flex items-center justify-between border-t border-border pt-4">
          <div>
            <h4 className="text-sm font-medium text-ink">Opt in the checkout number when someone asks about its order</h4>
            <p className="text-theme-xs text-ink-muted">
              When anyone sends an order number, the number typed at checkout also gets that customer&apos;s next receipts, with a one-time
              note saying why. Turn off to stop it at once, including receipts to numbers that never wrote to us.
            </p>
          </div>
          <Switch checked={optInCheckout} onChange={setOptInCheckout} />
        </div>
        <div className="mt-4 flex items-center justify-between border-t border-border pt-4">
          <div>
            <h4 className="text-sm font-medium text-ink">Membership renewal reminders on WhatsApp</h4>
            <p className="text-theme-xs text-ink-muted">
              Shows members a &quot;Remind me on WhatsApp&quot; button (membership page, receipt and 3-days-before email). A member who
              sends that message gets one WhatsApp the day before their membership ends. Turn off to hide the button and stop the
              reminders; the emails carry on.
            </p>
          </div>
          <Switch checked={memberReminders} onChange={setMemberReminders} />
        </div>
      </div>

      <div className="flex justify-end">
        <Button type="button" onClick={handleSave} disabled={saving}>
          {saving ? "Saving…" : "Save Platform Settings"}
        </Button>
      </div>
    </div>
  );
}
