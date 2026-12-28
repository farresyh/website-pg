import { StatusText } from "@/components/orders/StatusText";
import { formatDateTime } from "@/lib/datetime";
import type { ResellerRow } from "@/lib/resellers";

export const DEACTIVATION_REASON: Record<string, string> = {
  manual: "by an admin",
  dormant: "for inactivity",
  closed: "account closed",
};

/** ADR-142 decision 26: a reseller's status, with why and since when it is off. */
export default function ResellerStatusCell({ reseller }: { reseller: ResellerRow }) {
  const reason = reseller.deactivation_reason;
  return (
    <>
      <StatusText severity={reseller.is_active ? "success" : reason === "dormant" ? "warn" : "secondary"}>
        {reseller.is_active ? "Active" : "Inactive"}
      </StatusText>
      {!reseller.is_active && reason && (
        <p className="mt-1 text-theme-xs text-ink-subtle">
          {DEACTIVATION_REASON[reason] ?? reason}
          {reseller.deactivated_at && <>, {formatDateTime(reseller.deactivated_at)}</>}
        </p>
      )}
      {!reseller.rebate_eligible && <p className="mt-1 text-theme-xs text-ink-subtle">Not in the rebate programme</p>}
    </>
  );
}
