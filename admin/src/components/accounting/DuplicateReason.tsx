"use client";

/** ADR-083 2026-12-29 addendum, decision 6: the backend found an earlier record like this one; the admin says why both are real. */

import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";

export function DuplicateReason({ id, message, value, onChange }: { id: string; message: string; value: string; onChange: (v: string) => void }) {
  return (
    <div className="space-y-2 rounded-lg bg-warning-surface px-3 py-2 text-theme-sm text-warning-ink" role="alert">
      <p>{message}</p>
      <Label htmlFor={id}>Why this is a second payment</Label>
      <Textarea id={id} value={value} onChange={(e) => onChange(e.target.value)} rows={2} maxLength={500} placeholder="e.g. Two servers were billed on the same day." />
    </div>
  );
}
