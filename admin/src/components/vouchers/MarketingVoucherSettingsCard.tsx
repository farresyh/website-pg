"use client";

/** ADR-153 decisions 3 and 4: which envelope pays marketing vouchers, and their default expiry. Super Admin. */

import { useState } from "react";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { SimpleSelect } from "@/components/ui/select";
import { notify } from "@/components/ui/toast";
import { ReportCard } from "@/components/reports/ReportKit";
import { ApiError } from "@/lib/api-client";
import { saveMarketingVoucherSettings, type MarketingVoucherSettings } from "@/lib/vouchers";

export default function MarketingVoucherSettingsCard({ settings, onSaved }: { settings: MarketingVoucherSettings; onSaved: () => void }) {
  const [envelopeId, setEnvelopeId] = useState(settings.envelope_id === null ? "" : String(settings.envelope_id));
  const [months, setMonths] = useState(String(settings.expiry_months));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function save(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await saveMarketingVoucherSettings({
        ...(envelopeId ? { marketing_voucher_envelope_id: Number(envelopeId) } : {}),
        marketing_voucher_expiry_months: Number(months),
      });
      onSaved();
      notify.success("Marketing voucher settings saved");
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not save the settings.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <ReportCard
      title="Marketing voucher settings"
      subtitle="New vouchers are charged to this envelope when created. A change applies to new vouchers only: each voucher's unspent part returns to the envelope it was charged to."
    >
      <form onSubmit={save} className="grid grid-cols-1 gap-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-end">
        <div>
          <Label htmlFor="mv-envelope">Envelope</Label>
          <SimpleSelect
            id="mv-envelope"
            options={[{ value: "", label: "Not set" }, ...settings.envelopes.map((e) => ({ value: String(e.id), label: e.name }))]}
            value={envelopeId}
            onChange={setEnvelopeId}
          />
        </div>
        <div>
          <Label htmlFor="mv-months">Default expiry (months)</Label>
          <Input id="mv-months" inputMode="numeric" value={months} onChange={(e) => setMonths(e.target.value)} required />
        </div>
        <Button type="submit" disabled={busy}>
          {busy ? "Saving…" : "Save"}
        </Button>
      </form>
      {error && <p className="mt-3 text-sm text-danger-ink">{error}</p>}
    </ReportCard>
  );
}
