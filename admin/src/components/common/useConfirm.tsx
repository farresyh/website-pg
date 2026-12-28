"use client";

import { useState, type ReactNode } from "react";
import ConfirmModal from "@/components/common/ConfirmModal";

interface Question {
  title: string;
  /** What happens, and what cannot be undone. */
  body: ReactNode;
  confirmLabel: string;
  danger?: boolean;
  /** Reports its own errors; the question closes when it settles. */
  onConfirm: () => Promise<unknown>;
}

/**
 * Asks before a one-click action that takes something away or acts at once.
 * Render `confirmDialog` once, then call `ask({...})` from the button.
 */
export function useConfirm() {
  const [question, setQuestion] = useState<Question | null>(null);
  const [busy, setBusy] = useState(false);

  async function confirm() {
    if (!question || busy) return;
    setBusy(true);
    try {
      await question.onConfirm();
    } finally {
      setBusy(false);
      setQuestion(null);
    }
  }

  const confirmDialog = (
    <ConfirmModal
      open={question !== null}
      onClose={() => { if (!busy) setQuestion(null); }}
      title={question?.title}
      confirmLabel={question?.confirmLabel ?? ""}
      danger={question?.danger}
      disabled={busy}
      onConfirm={() => void confirm()}
    >
      <div className="text-sm text-ink-muted">{question?.body}</div>
    </ConfirmModal>
  );

  return { ask: setQuestion, confirmDialog };
}
