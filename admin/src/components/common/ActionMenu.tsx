"use client";

import { Fragment, useState } from "react";
import { ChevronDown } from "@primeicons/react/chevron-down";
import { Button } from "@/components/ui/button";
import { Popover, PopoverClose, PopoverPopup, PopoverPortal, PopoverPositioner } from "@/components/ui/popover";

export interface ActionMenuItem {
  label: string;
  onSelect: () => void;
  danger?: boolean;
}

/** One button for a row with many actions. Each group is set apart by a line. Same anchor pattern as `ui/download-menu`. */
export default function ActionMenu({ label, ariaLabel, groups, disabled }: { label: string; ariaLabel: string; groups: ActionMenuItem[][]; disabled?: boolean }) {
  const [open, setOpen] = useState(false);
  const [anchor, setAnchor] = useState<HTMLSpanElement | null>(null);

  return (
    <>
      <span ref={setAnchor}>
        <Button size="small" variant="outlined" disabled={disabled} aria-haspopup="menu" aria-expanded={open} aria-label={ariaLabel} onClick={() => setOpen((v) => !v)}>
          {label}
          <ChevronDown />
        </Button>
      </span>
      <Popover open={open} onOpenChange={(e) => setOpen(e.value ?? false)} anchor={anchor}>
        <PopoverPortal>
          <PopoverPositioner side="bottom" align="end" sideOffset={6}>
            <PopoverPopup className="w-52 p-1" role="menu">
              {groups.map((items, i) => (
                <Fragment key={i}>
                  {i > 0 && <div role="separator" className="my-1 border-t border-border" />}
                  {items.map((item) => (
                    <PopoverClose
                      key={item.label}
                      role="menuitem"
                      onClick={item.onSelect}
                      className={`block w-full rounded-md px-3 py-2 text-left text-[13px] hover:bg-overlay ${item.danger ? "text-danger-ink" : "text-ink"}`}
                    >
                      {item.label}
                    </PopoverClose>
                  ))}
                </Fragment>
              ))}
            </PopoverPopup>
          </PopoverPositioner>
        </PopoverPortal>
      </Popover>
    </>
  );
}
