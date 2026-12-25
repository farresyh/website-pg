"use client";

/**
 * ADR-075 / PR-F build addendum decision 3: link/unlink a WhatsApp
 * group to this Reseller (Bot channel account identity). The linking UI
 * is WhatsAppGroupLinker, shared with manual suppliers (ADR-125).
 */

import React from "react";
import Modal from "@/components/common/Modal";
import WhatsAppGroupLinker from "@/components/whatsapp/WhatsAppGroupLinker";
import {
  listResellerWhatsAppGroups,
  linkResellerWhatsAppGroup,
  updateResellerWhatsAppGroupStatus,
  type ResellerRow,
} from "@/lib/resellers";

interface Props {
  isOpen: boolean;
  onClose: () => void;
  reseller: ResellerRow;
}

export default function ResellerWhatsAppGroupsModal({ isOpen, onClose, reseller }: Props) {
  return (
    <Modal open={isOpen} onClose={onClose} title={<>{reseller.business_name} — WhatsApp Groups</>} size="2xl">
      {isOpen && (
        <WhatsAppGroupLinker
          key={reseller.id}
          ownerNoun="reseller"
          loadGroups={() => listResellerWhatsAppGroups(reseller.id)}
          link={(groupId) => linkResellerWhatsAppGroup(reseller.id, groupId)}
          setActive={(groupId, isActive) => updateResellerWhatsAppGroupStatus(reseller.id, groupId, isActive)}
        />
      )}
    </Modal>
  );
}
