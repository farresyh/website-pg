import type { PaymentChannel } from "@/lib/payment-methods";
import { GroupMarks, groupChannels, SecurePaymentNote, type ChannelGroup } from "@/components/payment/PaymentMarks";

/**
 * ADR-022 multi-gateway review addendum, decision 12: the active methods only,
 * from the same catalog as the checkout picker, so the homepage never promises
 * a method that is not switched on. No processor's mark (decision 11).
 * A lone mark carries its name so the plate is not empty; several marks sit
 * side by side alone, as the banks do, and the line below names them all.
 */
function describe(group: ChannelGroup): string {
  if (group.key === "fpx") return "Maybank, CIMB, Public Bank, RHB & more";
  if (group.key === "duitnow_qr") return "Scan & pay with any Malaysian banking or e-wallet app";
  return group.channels.map((c) => c.label).join(", ");
}

const GRID_COLUMNS: Record<number, string> = { 1: "lg:grid-cols-1", 2: "lg:grid-cols-2", 3: "lg:grid-cols-3", 4: "lg:grid-cols-4" };

export default function PaymentMethodsSection({ channels = [] }: { channels?: PaymentChannel[] }) {
  const groups = groupChannels(channels);
  if (groups.length === 0) return null;

  return (
    <section className="mx-auto max-w-[1200px] px-4 py-9 lg:py-12">
      <div className="text-center">
        <h2 className="font-display text-headline-md tracking-tight">Trusted Payment Methods</h2>
        <p className="mt-1.5 text-sm text-on-surface-variant">
          Fast, licensed, and encrypted payments backed by official payment providers
        </p>
      </div>

      <div className={`mt-8 grid grid-cols-1 gap-4 sm:grid-cols-2 ${GRID_COLUMNS[groups.length] ?? "lg:grid-cols-4"}`}>
        {groups.map((group) => (
          <div
            key={group.key}
            className="flex flex-col rounded-lg border-2 border-ink bg-surface-container-lowest p-4 neo transition-all hover:bg-surface-container-low"
          >
            <div className="flex h-14 w-full items-center justify-center gap-3 rounded-md border border-ink/10 bg-white p-2">
              <GroupMarks group={group} className={group.key === "fpx" ? "h-8 w-auto" : "h-10 w-auto"} labelled={group.key !== "fpx" && group.channels.length === 1} />
            </div>
            <div className="mt-3.5 flex items-center gap-2">
              <h3 className="font-display text-[14px] font-bold text-on-surface">{group.label}</h3>
              <span className="inline-flex items-center rounded-full bg-success/10 px-2 py-0.5 text-[10px] font-semibold text-success">
                Active
              </span>
            </div>
            <p className="mt-1 text-[12px] leading-relaxed text-on-surface-variant">{describe(group)}</p>
          </div>
        ))}
      </div>

      <div className="mt-8 flex justify-center border-t-2 border-ink/10 pt-6">
        <SecurePaymentNote />
      </div>
    </section>
  );
}
