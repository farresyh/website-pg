import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { downloadReceipt } from "@/lib/reseller-portal";

/** Downloads a Payment Receipt (ADR-131 decision 9) for the signed-in reseller; a failure is a sticky toast. */
export async function saveReceipt(receiptNumber: string): Promise<void> {
  const session = getClientSession();
  if (!session) return;
  try {
    await downloadReceipt(session.token, receiptNumber);
  } catch (err) {
    notify.stickyError("Could not download the receipt", err instanceof ApiError ? err.message : "Please try again.");
  }
}
