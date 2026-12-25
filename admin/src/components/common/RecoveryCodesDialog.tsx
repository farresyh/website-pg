"use client";

import React from "react";
import Modal from "@/components/common/Modal";
import { Button } from "@/components/ui/button";

/** ADR-121: freshly generated recovery codes, shown once. */
export default function RecoveryCodesDialog({ codes, onClose }: { codes: string[] | null; onClose: () => void }) {
  return (
    <Modal open={codes !== null} onClose={onClose} title="New recovery codes" size="sm" hideClose>
      <div className="space-y-4 text-sm">
        <p>Your old codes no longer work. Each of these signs you in once; they are shown only now.</p>
        <ul className="grid grid-cols-2 gap-2 rounded border border-border p-3 font-mono">
          {codes?.map((c) => (
            <li key={c} className="select-all">
              {c}
            </li>
          ))}
        </ul>
        <div className="flex justify-end">
          <Button type="button" onClick={onClose}>
            I&apos;ve saved them
          </Button>
        </div>
      </div>
    </Modal>
  );
}
