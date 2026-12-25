"use client";

import type { ReactNode } from "react";
import Modal from "@/components/common/Modal";
import { Button } from "@/components/ui/button";

interface ConfirmModalProps {
  open: boolean;
  onClose: () => void;
  title: ReactNode;
  confirmLabel: string;
  onConfirm: () => void;
  /** Red button, for an action that takes something away. */
  danger?: boolean;
  disabled?: boolean;
  children: ReactNode;
}

/** A question with Cancel and one action (ADR-157). The page closes it when the action is done. */
export default function ConfirmModal({ open, onClose, title, confirmLabel, onConfirm, danger = false, disabled, children }: ConfirmModalProps) {
  return (
    <Modal
      open={open}
      onClose={onClose}
      title={title}
      hideClose
      footer={
        <>
          <Button variant="outlined" onClick={onClose}>
            Cancel
          </Button>
          <Button severity={danger ? "danger" : undefined} disabled={disabled} onClick={onConfirm}>
            {confirmLabel}
          </Button>
        </>
      }
    >
      {children}
    </Modal>
  );
}
