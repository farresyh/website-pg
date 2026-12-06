"use client";

import { useState } from "react";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { applyBulkMarkup, updatePlatformSettings, type PlatformSettings } from "@/lib/settings";
import { Switch } from "@/components/ui/switch";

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
  const [optInCheckout, setOptInCheckout] = useState(platform.opt_in_checkout_on_order_message);
  const [memberReminders, setMemberReminders] = useState(platform.membership_whatsapp_reminders_enabled);
  const [deliveryEstimate, setDeliveryEstimate] = useState(platform.delivery_estimate);
  const [supportHours, setSupportHours] = useState(platform.support_hours ?? "");
  const [tickerEnabled, setTickerEnabled] = useState(platform.recent_purchases_ticker_enabled);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const [markupPercent, setMarkupPercent] = useState("");
  const [applyingMarkup, setApplyingMarkup] = useState(false);
  const [markupResult, setMarkupResult] = useState<string | null>(null);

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

    setSaving(true);
    try {
      await updatePlatformSettings({
        maintenance_mode: maintenanceMode,
        maintenance_message: maintenanceMessage || null,
        vip_spend_threshold_sen: vipThresholdSen,
        whatsapp_notifications_enabled: whatsappEnabled,
        payment_receipt_email_enabled: receiptEmail,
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

  async function handleApplyMarkup() {
    const percent = parseFloat(markupPercent);
    if (!Number.isFinite(percent) || percent < 0) {
      setError("Enter a valid markup percentage.");
      return;
    }
    if (!confirm(`Apply ${percent}% markup to every package, active or inactive? This recomputes standard_selling_price for all of them (combos with a Custom Markup % or Custom Price override are left untouched) and cannot be undone in bulk.`)) {
      return;
    }

    setApplyingMarkup(true);
    setMarkupResult(null);
    try {
      const result = await applyBulkMarkup(percent);
      setMarkupResult(`${result.packages_updated} package${result.packages_updated === 1 ? "" : "s"} updated.`);
      notify.success("Bulk markup applied", `${result.packages_updated} package${result.packages_updated === 1 ? "" : "s"} updated.`);
    } catch (err) {
      notify.error("Could not apply bulk markup", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setApplyingMarkup(false);
    }
  }

  return (
    <div className="space-y-5">
      {error && (
        <p className="rounded-lg bg-error-50 px-3 py-2 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{error}</p>
      )}

      <div className="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <Label htmlFor="currency">Currency</Label>
            <Input id="currency" value={platform.currency} disabled />
            <p className="mt-1 text-theme-xs text-gray-500 dark:text-gray-400">Multi-currency is Phase 2 — locked to MYR for now.</p>
          </div>
          <div>
            <Label htmlFor="payment_channels">Payment channels &amp; fees</Label>
            <Input id="payment_channels" value="Managed in Payment Methods" disabled />
            <p className="mt-1 text-theme-xs text-gray-500 dark:text-gray-400">Stays at /middleware/payment-methods — not moved here.</p>
          </div>
          <div>
            <Label htmlFor="vip_spend_threshold">VIP spend threshold (RM)</Label>
            <Input id="vip_spend_threshold" value={vipThresholdRm} onChange={(e) => setVipThresholdRm(e.target.value)} placeholder="5000" />
            <p className="mt-1 text-theme-xs text-gray-500 dark:text-gray-400">Lifetime spend a customer needs to be tagged VIP in Customer Analytics (ADR-049).</p>
          </div>
        </div>
      </div>

      <div className="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
        <h3 className="mb-1 text-sm font-semibold text-gray-800 dark:text-white/90">Storefront facts</h3>
        <p className="mb-3 text-theme-xs text-gray-500 dark:text-gray-400">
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
            <p className="mt-1 text-theme-xs text-gray-500 dark:text-gray-400">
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
            <p className="mt-1 text-theme-xs text-gray-500 dark:text-gray-400">Leave empty to show &quot;WhatsApp Support&quot; with no hours.</p>
          </div>
        </div>
        <div className="mt-4 flex items-center justify-between gap-4 border-t border-gray-100 pt-4 dark:border-gray-800">
          <div>
            <h4 className="text-sm font-medium text-gray-800 dark:text-white/90">Recent purchases ticker</h4>
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">
              Scrolls each brand&apos;s 10 latest delivered orders under the mobile banner: game, package and how long ago. No customer
              details, reseller or test orders. Hidden on a brand with no delivered order yet.
            </p>
          </div>
          <Switch checked={tickerEnabled} onChange={setTickerEnabled} />
        </div>
      </div>

      <div className="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
        <h3 className="mb-1 text-sm font-semibold text-gray-800 dark:text-white/90">Bulk markup update</h3>
        <p className="mb-3 text-theme-xs text-gray-500 dark:text-gray-400">
          Applies a markup % to every package&apos;s (active or inactive) <code>markup_percent</code>, recomputing{" "}
          <code>standard_selling_price</code> for each. Combo packages follow along via their Sum of Components price —
          a combo with a Custom Markup % or Custom Price override keeps that override untouched.
        </p>
        <div className="flex items-end gap-3">
          <div className="w-32">
            <Label htmlFor="markup_percent">Markup %</Label>
            <Input id="markup_percent" value={markupPercent} onChange={(e) => setMarkupPercent(e.target.value)} placeholder="15" />
          </div>
          <Button type="button" variant="outlined" size="small" onClick={handleApplyMarkup} disabled={applyingMarkup || !markupPercent}>
            {applyingMarkup ? "Applying…" : "Apply to All Packages"}
          </Button>
        </div>
        {markupResult && <p className="mt-2 text-theme-xs text-success-600">{markupResult}</p>}
      </div>

      <div className="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
        <div className="flex items-center justify-between">
          <div>
            <h3 className="text-sm font-semibold text-gray-800 dark:text-white/90">Maintenance mode</h3>
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">Blocks new checkouts only — browsing and order tracking stay live.</p>
          </div>
          <Switch checked={maintenanceMode} onChange={setMaintenanceMode} />
        </div>
        {maintenanceMode && (
          <div className="mt-4">
            <Label htmlFor="maintenance_message">Message shown to customers</Label>
            <textarea
              id="maintenance_message"
              value={maintenanceMessage}
              onChange={(e) => setMaintenanceMessage(e.target.value)}
              rows={2}
              className="w-full rounded-lg border border-gray-300 bg-transparent px-4 py-2.5 text-sm text-gray-800 shadow-theme-xs placeholder:text-gray-400 focus:border-brand-300 focus:outline-hidden focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
              placeholder="The store is temporarily unavailable for maintenance. Please try again shortly."
            />
          </div>
        )}
      </div>

      <div className="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
        <div className="flex items-center justify-between gap-4">
          <div>
            <h3 className="text-sm font-semibold text-gray-800 dark:text-white/90">Order payment receipt email</h3>
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">
              Emails every storefront buyer a receipt in their brand&apos;s name when an order is paid, on any payment method, a voucher
              full cover included. Reseller wallet, test and Membership payments are left out. Turning it on sends nothing for orders
              already paid. Once one real receipt has arrived, turn off CHIP&apos;s own &quot;Notify customers about successful
              payments&quot;.
            </p>
          </div>
          <Switch checked={receiptEmail} onChange={setReceiptEmail} />
        </div>
      </div>

      <div className="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
        <div className="flex items-center justify-between">
          <div>
            <h3 className="text-sm font-semibold text-gray-800 dark:text-white/90">Customer WhatsApp notifications</h3>
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">
              Sends voucher codes, and receipts to customers who opted in, from the customer-support WhatsApp number. Turn off to stop all sends at once.
            </p>
          </div>
          <Switch checked={whatsappEnabled} onChange={setWhatsappEnabled} />
        </div>
        <div className="mt-4 flex items-center justify-between border-t border-gray-100 pt-4 dark:border-gray-800">
          <div>
            <h4 className="text-sm font-medium text-gray-800 dark:text-white/90">Opt in the checkout number when someone asks about its order</h4>
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">
              When anyone sends an order number, the number typed at checkout also gets that customer&apos;s next receipts, with a one-time
              note saying why. Turn off to stop it at once, including receipts to numbers that never wrote to us.
            </p>
          </div>
          <Switch checked={optInCheckout} onChange={setOptInCheckout} />
        </div>
        <div className="mt-4 flex items-center justify-between border-t border-gray-100 pt-4 dark:border-gray-800">
          <div>
            <h4 className="text-sm font-medium text-gray-800 dark:text-white/90">Membership renewal reminders on WhatsApp</h4>
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">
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
