"use client";

/** ADR-131 decision 11: the seller details printed on every Payment Receipt. */

import { useState } from "react";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { updatePlatformSettings, type PlatformSettings } from "@/lib/settings";

const CARD = "rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]";

export default function CompanyDetailsSection({ platform, onSaved }: { platform: PlatformSettings; onSaved: () => void }) {
  const [legalName, setLegalName] = useState(platform.company_legal_name ?? "");
  const [regNo, setRegNo] = useState(platform.company_reg_no ?? "");
  const [address, setAddress] = useState(platform.company_address ?? "");
  const [savingCompany, setSavingCompany] = useState(false);

  async function handleSaveCompany() {
    setSavingCompany(true);
    try {
      // The platform-settings route still requires its other fields, so they go back unchanged.
      await updatePlatformSettings({
        maintenance_mode: platform.maintenance_mode,
        maintenance_message: platform.maintenance_message,
        vip_spend_threshold_sen: platform.vip_spend_threshold_sen,
        whatsapp_notifications_enabled: platform.whatsapp_notifications_enabled,
        company_legal_name: legalName.trim() || null,
        company_reg_no: regNo.trim() || null,
        company_address: address.trim() || null,
      });
      notify.success("Company details saved");
      onSaved();
    } catch (err) {
      notify.error("Could not save the company details", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSavingCompany(false);
    }
  }

  return (
    <div className={CARD}>
        <h3 className="mb-1 text-sm font-semibold text-gray-800 dark:text-white/90">Company details (shown on receipts)</h3>
        <p className="mb-4 text-theme-xs text-gray-500 dark:text-gray-400">
          The seller on every Payment Receipt. A receipt is built when it is opened, so a change here also changes how
          earlier receipts print.
        </p>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <Label htmlFor="company_legal_name">Legal name</Label>
            <Input id="company_legal_name" value={legalName} maxLength={255} onChange={(e) => setLegalName(e.target.value)} />
          </div>
          <div>
            <Label htmlFor="company_reg_no">Registration number (SSM)</Label>
            <Input id="company_reg_no" value={regNo} maxLength={64} onChange={(e) => setRegNo(e.target.value)} />
          </div>
        </div>
        <div className="mt-4">
          <Label htmlFor="company_address">Registered address</Label>
          <textarea
            id="company_address"
            value={address}
            onChange={(e) => setAddress(e.target.value)}
            rows={3}
            maxLength={500}
            className="w-full rounded-lg border border-gray-300 bg-transparent px-4 py-2.5 text-sm text-gray-800 shadow-theme-xs placeholder:text-gray-400 focus:border-brand-300 focus:outline-hidden focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
          />
        </div>
        <div className="mt-4 flex justify-end">
          <Button type="button" onClick={handleSaveCompany} disabled={savingCompany}>
            {savingCompany ? "Saving…" : "Save Company Details"}
          </Button>
        </div>
      </div>
  );
}
