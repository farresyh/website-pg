'use client';

import { cn } from '@/lib/utils';
import {
    TabsListProps,
    TabsPanelProps,
    TabsPanelsProps,
    TabsRootProps,
    TabsTabProps,
    Tabs as PRTabs
} from 'primereact/tabs';
import * as React from 'react';

function Tabs({ ...props }: TabsRootProps) {
    return <PRTabs.Root {...props} />;
}

function TabsList({ className, ...props }: TabsListProps) {
    return (
        <PRTabs.List
            className={cn('relative flex items-center gap-1 overflow-x-auto border-b border-border', className)}
            {...props}
        />
    );
}

function TabsTab({ className, ...props }: TabsTabProps) {
    return (
        <PRTabs.Tab
            className={cn(
                'relative shrink-0 whitespace-nowrap px-3 py-2.5 text-theme-sm font-medium text-ink-muted transition-colors hover:text-ink data-active:text-cyan-ink',
                className
            )}
            {...props}
            type="button"
        />
    );
}

function TabsIndicator({ className }: { className?: string }) {
    return (
        <PRTabs.Indicator
            className={cn(
                // PrimeReact measures the active tab into these variables; nothing drew the bar from them,
                // so it rendered 0 px wide on every Tabs (found on the portal's Billing tab, 2026-11-26).
                'absolute bottom-0 left-[var(--px-active-bar-left)] h-0.5 w-[var(--px-active-bar-width)] rounded-full bg-cyan-600 transition-[left,width] duration-200',
                className
            )}
        />
    );
}

function TabsPanels({ className, ...props }: TabsPanelsProps) {
    return <PRTabs.Panels className={cn('pt-5', className)} {...props} />;
}

function TabsPanel({ className, ...props }: TabsPanelProps) {
    return <PRTabs.Panel className={cn('outline-none', className)} {...props} />;
}

export { Tabs, TabsIndicator, TabsList, TabsPanel, TabsPanels, TabsTab };
