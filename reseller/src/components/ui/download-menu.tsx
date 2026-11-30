'use client';

import { ChevronDown } from '@primeicons/react/chevron-down';
import { Download } from '@primeicons/react/download';
import * as React from 'react';
import { Button } from './button';
import { Popover, PopoverClose, PopoverPopup, PopoverPortal, PopoverPositioner } from './popover';

export interface DownloadMenuItem {
    label: string;
    onSelect: () => Promise<void>;
}

/**
 * One "Download" button opening a short list of files (ADR-152 decision 7:
 * a statement PDF and its order CSV). Manual anchor pattern, as the Reports
 * Export menu: the trigger needs a ref. Shows "Downloading…" while a file is
 * fetched and hands a failure to `onError`.
 */
function DownloadMenu({ items, label = 'Download', onError }: { items: DownloadMenuItem[]; label?: string; onError?: (message: string) => void }) {
    const [open, setOpen] = React.useState(false);
    const [busy, setBusy] = React.useState(false);
    const [anchor, setAnchor] = React.useState<HTMLSpanElement | null>(null);

    const select = async (item: DownloadMenuItem) => {
        setBusy(true);
        try {
            await item.onSelect();
        } catch (err) {
            onError?.(err instanceof Error ? err.message : 'The download failed. Try again.');
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <span ref={setAnchor}>
                <Button variant="outlined" severity="secondary" size="small" disabled={busy} aria-haspopup="menu" onClick={() => setOpen((v) => !v)}>
                    <Download />
                    {busy ? 'Downloading…' : label}
                    <ChevronDown />
                </Button>
            </span>
            <Popover open={open} onOpenChange={(e) => setOpen(e.value ?? false)} anchor={anchor}>
                <PopoverPortal>
                    <PopoverPositioner side="bottom" align="end" sideOffset={6}>
                        <PopoverPopup className="w-52 p-1" role="menu">
                            {items.map((item) => (
                                <PopoverClose
                                    key={item.label}
                                    role="menuitem"
                                    onClick={() => void select(item)}
                                    className="block w-full rounded-md px-3 py-2 text-left text-[13px] text-ink hover:bg-overlay"
                                >
                                    {item.label}
                                </PopoverClose>
                            ))}
                        </PopoverPopup>
                    </PopoverPositioner>
                </PopoverPortal>
            </Popover>
        </>
    );
}

export { DownloadMenu };
