'use client';

import { cn } from '@/lib/utils';
import * as React from 'react';

/**
 * Item 229: a foreign record's money as its customer holds it (S$, ₱), under
 * the RM book a staff or partner screen shows. The backend formats it
 * (`Order::chargeDisplay()`, the voucher's `charge`); null renders nothing,
 * so a Malaysian row looks as before. Synced to the portal.
 */
function ChargeNote({ label, value, className }: { label: string; value: string | null | undefined; className?: string }) {
    if (!value) return null;

    return (
        // The size stays outside `cn()`: tailwind-merge reads `text-theme-xs` as a colour and drops it.
        <span className={`text-theme-xs text-ink-muted ${cn('block', className)}`}>
            {label} <span className="font-mono">{value}</span>
        </span>
    );
}

export { ChargeNote };
