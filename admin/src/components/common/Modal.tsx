"use client";

import type { ReactNode } from "react";
import { Times as CloseIcon } from "@primeicons/react/times";
import {
  Dialog,
  DialogBackdrop,
  DialogClose,
  DialogContent,
  DialogFooter,
  DialogHeader,
  DialogHeaderActions,
  DialogPopup,
  DialogPortal,
  DialogPositioner,
  DialogTitle,
} from "@/components/ui/dialog";

const WIDTH = {
  sm: "max-w-sm",
  md: "max-w-md",
  lg: "max-w-lg",
  "2xl": "max-w-2xl",
  "3xl": "max-w-3xl",
  "5xl": "max-w-5xl",
};

interface ModalProps {
  open: boolean;
  /** Runs on the X, Escape or a click outside. */
  onClose: () => void;
  title: ReactNode;
  size?: keyof typeof WIDTH;
  /** Leaves out the X, for a dialog whose own buttons close it. */
  hideClose?: boolean;
  /** Stays in view while the body scrolls. */
  footer?: ReactNode;
  children: ReactNode;
}

/**
 * The admin's dialog frame (ADR-157). A form that must own its header and
 * footer (the supplier modals) still composes `ui/dialog` itself.
 */
export default function Modal({ open, onClose, title, size = "md", hideClose = false, footer, children }: ModalProps) {
  return (
    <Dialog open={open} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className={WIDTH[size]}>
            <DialogHeader>
              <DialogTitle>{title}</DialogTitle>
              {!hideClose && (
                <DialogHeaderActions>
                  <DialogClose aria-label="Close">
                    <CloseIcon className="h-5 w-5" />
                  </DialogClose>
                </DialogHeaderActions>
              )}
            </DialogHeader>
            <DialogContent>{children}</DialogContent>
            {footer && <DialogFooter>{footer}</DialogFooter>}
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
