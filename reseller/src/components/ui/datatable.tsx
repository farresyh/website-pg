'use client';
import { cn } from '@/lib/utils';
import { Spinner } from '@primeicons/react/spinner';
import type {
    DataTableCellProps,
    DataTableColumnReorderIndicatorDownProps,
    DataTableColumnReorderIndicatorUpProps,
    DataTableColumnReorderTargetProps,
    DataTableColumnResizeIndicatorProps,
    DataTableColumnResizerProps,
    DataTableEmptyTBodyProps,
    DataTableFooterProps,
    DataTableFrozenTBodyProps,
    DataTableHeaderProps,
    DataTableLoadingProps,
    DataTablePaginationProps,
    DataTableRootProps,
    DataTableRowProps,
    DataTableSortIndicatorProps,
    DataTableSortOrderProps,
    DataTableSortProps,
    DataTableTBodyProps,
    DataTableTFootCellProps,
    DataTableTFootProps,
    DataTableTFootRowProps,
    DataTableTHeadCellProps,
    DataTableTHeadProps,
    DataTableTHeadRowProps,
    DataTableTableContainerProps,
    DataTableTableProps
} from '@primereact/types/primitive/datatable';
import { DataTable as PRDataTable, useDataTableContext } from 'primereact/datatable';
import { Skeleton } from 'primereact/skeleton';
import * as React from 'react';

function hasRows(data: DataTableRootProps['data']): boolean {
    return Array.isArray(data) && data.length > 0;
}

// ADR-104 2026-11-26 addendum: `loading` with rows on screen (a refetch)
// dims them under the spinner; with none yet, DataTableTBody shows skeletons.
function DataTable({ className, children, ...props }: DataTableRootProps) {
    return (
        <PRDataTable.Root className={cn('group/datatable relative', className)} {...props}>
            {children}
            {props.loading && hasRows(props.data) && <DataTableLoading />}
        </PRDataTable.Root>
    );
}

function DataTableHeader({ className, ...props }: DataTableHeaderProps) {
    return <PRDataTable.Header className={cn('py-2 px-3.5 border-b border-border', 'bg-surface', 'text-ink', className)} {...props} />;
}

function DataTableFooter({ className, ...props }: DataTableFooterProps) {
    return <PRDataTable.Footer className={cn('py-2 px-3.5 border-b border-border', 'bg-surface', 'text-ink', className)} {...props} />;
}

function DataTableTableContainer({ className, ...props }: DataTableTableContainerProps) {
    return <PRDataTable.TableContainer className={cn('relative', className)} {...props} />;
}

function DataTableTable({ className, ...props }: DataTableTableProps) {
    return <PRDataTable.Table className={cn('border-spacing-0 w-full border-separate text-sm', className)} {...props} />;
}

function DataTableTHead({ className, ...props }: DataTableTHeadProps) {
    return <PRDataTable.THead className={cn('group-data-scrollable/datatable:top-0 group-data-scrollable/datatable:z-[1]', className)} {...props} />;
}

function DataTableTHeadRow({ className, ...props }: DataTableTHeadRowProps) {
    return <PRDataTable.THeadRow className={cn('', className)} {...props} />;
}

const DataTableTHeadTitle = PRDataTable.THeadTitle;

function DataTableTHeadCell({ className, frozen, ...props }: DataTableTHeadCellProps) {
    return (
        <PRDataTable.THeadCell
            frozen={frozen}
            className={cn(
                'group/th relative py-2 px-3.5 font-semibold text-start transition-colors duration-200',
                'border-b border-border',
                'bg-surface',
                'text-ink',
                // sortable (has Sort child)
                'has-data-[part=sort]:cursor-pointer has-data-[part=sort]:select-none',
                'has-data-[part=sort]:focus-visible:outline',
                'has-data-[part=sort]:focus-visible:-outline-offset-1 has-data-[part=sort]:focus-visible:outline-focus-ring',
                // hover when sortable & not currently sorted
                'has-data-[part=sort]:not-has-data-sorted:hover:bg-subtle has-data-[part=sort]:not-has-data-sorted:hover:text-ink',
                // sorted
                'has-data-sorted:bg-highlight',
                'group-data-[show-gridlines]/datatable:border-e group-data-[show-gridlines]/datatable:border-border last:border-e-0',
                'group-data-resizable-columns/datatable:box-border group-data-resizable-columns/datatable:overflow-hidden group-data-resizable-columns/datatable:whitespace-nowrap',
                frozen &&
                    cn(
                        'sticky z-[1]',
                        'data-[frozen-edge=left]:shadow-[inset_-1px_0_0_0_var(--color-border)]',
                        'data-[frozen-edge=right]:shadow-[inset_1px_0_0_0_var(--color-border)]'
                    ),
                // size variants
                'group-data-[size=small]/datatable:py-0.5 group-data-[size=small]/datatable:px-1.5',
                'group-data-[size=large]/datatable:py-3 group-data-[size=large]/datatable:px-4.5',
                className
            )}
            {...props}
        />
    );
}

// ADR-104 / PRD §16 item 128: `<DataTable loading>` with no rows yet swaps
// the body for skeleton rows, one bar per header column, so every list gets
// the same first-load state without its own "Loading…" text.
const SKELETON_ROWS = 5;

function DataTableSkeletonTBody({ className }: { className?: string }) {
    const ref = React.useRef<HTMLTableSectionElement>(null);
    const [columns, setColumns] = React.useState(1);

    // Read the live header so hidden/optional columns are matched; runs before paint.
    React.useLayoutEffect(() => {
        setColumns(ref.current?.closest('table')?.tHead?.rows[0]?.cells.length ?? 1);
    }, []);

    return (
        <tbody ref={ref} className={className} aria-busy="true" data-part="skeleton">
            {Array.from({ length: SKELETON_ROWS }, (_, row) => (
                <tr key={row} className="bg-surface">
                    {Array.from({ length: columns }, (_, col) => (
                        <td key={col} className="py-4 px-5 border-b border-border">
                            <Skeleton className="h-4 w-full max-w-40 animate-pulse rounded-md bg-border-strong" />
                        </td>
                    ))}
                </tr>
            ))}
        </tbody>
    );
}

function DataTableTBody({ className, ...props }: DataTableTBodyProps) {
    const datatable = useDataTableContext();

    if (datatable?.state?.loading && !hasRows(datatable.props?.data)) return <DataTableSkeletonTBody className={typeof className === 'string' ? className : undefined} />;

    return <PRDataTable.TBody className={cn('', className)} {...props} />;
}

function DataTableRow({ className, ...props }: DataTableRowProps) {
    return (
        <PRDataTable.Row
            className={cn(
                'bg-surface',
                'text-ink',
                // striped
                'group-data-striped-rows/datatable:even:bg-subtle',
                // selectable cursor
                'group-data-selection-mode/datatable:cursor-pointer',
                // hover
                'group-data-row-hover/datatable:hover:bg-subtle group-data-row-hover/datatable:hover:text-ink',
                'group-data-selection-mode/datatable:hover:bg-subtle group-data-selection-mode/datatable:hover:text-ink',
                // selected (highest priority)
                'data-selected:bg-highlight!',
                // row-reorder drop point
                'data-[dragpoint-top]:shadow-[inset_0_2px_0_0_var(--p-primary-color)]',
                'data-[dragpoint-bottom]:shadow-[inset_0_-2px_0_0_var(--p-primary-color)]',
                className
            )}
            {...props}
        />
    );
}

function DataTableCell({ className, frozen, ...props }: DataTableCellProps) {
    return (
        <PRDataTable.Cell
            frozen={frozen}
            className={cn(
                'text-start py-2 px-3.5 border-b border-border',
                'group-data-[show-gridlines]/datatable:border-e group-data-[show-gridlines]/datatable:border-border last:border-e-0',
                'group-data-resizable-columns/datatable:box-border group-data-resizable-columns/datatable:overflow-hidden group-data-resizable-columns/datatable:whitespace-nowrap',
                frozen &&
                    cn(
                        'sticky z-[1] bg-inherit',
                        'data-[frozen-edge=left]:shadow-[inset_-1px_0_0_0_var(--color-border)]',
                        'data-[frozen-edge=right]:shadow-[inset_1px_0_0_0_var(--color-border)]'
                    ),
                // size variants
                'group-data-[size=small]/datatable:py-0.5 group-data-[size=small]/datatable:px-1.5',
                'group-data-[size=large]/datatable:py-3 group-data-[size=large]/datatable:px-4.5',
                className
            )}
            {...props}
        />
    );
}

function DataTableEmptyTBody({ className, ...props }: DataTableEmptyTBodyProps) {
    return <PRDataTable.EmptyTBody className={cn('', className)} {...props} />;
}

function DataTableTFoot({ className, ...props }: DataTableTFootProps) {
    return <PRDataTable.TFoot className={cn('', className)} {...props} />;
}

function DataTableTFootRow({ className, ...props }: DataTableTFootRowProps) {
    return <PRDataTable.TFootRow className={cn('', className)} {...props} />;
}

function DataTableTFootCell({ className, ...props }: DataTableTFootCellProps) {
    return <PRDataTable.TFootCell className={cn('text-start py-2 px-3.5 font-semibold border-b border-border', 'bg-surface', 'text-ink', className)} {...props} />;
}

function DataTableSort({ className, ...props }: DataTableSortProps) {
    return <PRDataTable.Sort className={cn('group/sort inline-flex items-center gap-2 select-none', className)} {...props} />;
}

function DataTableSortIndicator({ className, match, ...props }: DataTableSortIndicatorProps) {
    return (
        <PRDataTable.SortIndicator
            match={match}
            className={cn(
                'text-xs text-ink-subtle transition-colors duration-200',
                match === 'unsorted' && 'group-has-[[data-part=sort]]/th:not-has-[[data-sorted]]/th:group-hover/th:text-ink-muted',
                className
            )}
            {...props}
        />
    );
}

function DataTableSortOrder({ className, ...props }: DataTableSortOrderProps) {
    return <PRDataTable.SortOrder className={cn('bg-cyan-600 text-on-cyan rounded-full min-w-5 h-5 inline-flex items-center justify-center text-[10px] font-bold', className)} {...props} />;
}

function DataTableLoading({ className, children, ...props }: DataTableLoadingProps) {
    return (
        <PRDataTable.Loading className={cn('bg-surface/50 text-ink-subtle absolute inset-0 z-10 flex items-center justify-center transition-colors duration-300', className)} {...props}>
            {children ?? <Spinner className="animate-spin w-7 h-7" />}
        </PRDataTable.Loading>
    );
}

function DataTablePagination({ className, ...props }: DataTablePaginationProps) {
    return (
        <PRDataTable.Pagination
            className={cn('flex items-center justify-center flex-wrap py-3 px-3.5 gap-1', 'border-t border-border', 'bg-surface text-ink', className)}
            {...props}
        />
    );
}

// pass-through for parts not yet styled
const DataTableCellEditor = PRDataTable.CellEditor;
const DataTableCellEditorDisplay = PRDataTable.CellEditorDisplay;
const DataTableCellEditorContent = PRDataTable.CellEditorContent;
const DataTableColumnReorder = PRDataTable.ColumnReorder;

function DataTableColumnReorderIndicatorUp({ className, ...props }: DataTableColumnReorderIndicatorUpProps) {
    return <PRDataTable.ColumnReorderIndicatorUp className={cn('absolute hidden text-cyan-600', className)} {...props} />;
}

function DataTableColumnReorderIndicatorDown({ className, ...props }: DataTableColumnReorderIndicatorDownProps) {
    return <PRDataTable.ColumnReorderIndicatorDown className={cn('absolute hidden text-cyan-600', className)} {...props} />;
}

function DataTableColumnReorderTarget({ className, ...props }: DataTableColumnReorderTargetProps) {
    return (
        <PRDataTable.ColumnReorderTarget
            className={cn(
                'relative flex items-center gap-2 w-full min-h-full box-border',
                'data-[drop-active]:bg-cyan-600/10',
                'data-[drop-active]:data-[drop-side=start]:shadow-[inset_2px_0_0_0_var(--p-primary-color)]',
                'data-[drop-active]:data-[drop-side=end]:shadow-[inset_-2px_0_0_0_var(--p-primary-color)]',
                className
            )}
            {...props}
        />
    );
}

function DataTableColumnResizer({ className, ...props }: DataTableColumnResizerProps) {
    return <PRDataTable.ColumnResizer className={cn('absolute inset-y-0 end-0 m-0 w-2 p-0 cursor-col-resize border border-transparent', className)} {...props} />;
}

function DataTableColumnResizeIndicator({ className, ...props }: DataTableColumnResizeIndicatorProps) {
    return <PRDataTable.ColumnResizeIndicator className={cn('absolute top-0 w-px z-10 bg-cyan-600', className)} {...props} />;
}

const DataTableColumnToggle = PRDataTable.ColumnToggle;
const DataTableExport = PRDataTable.Export;
const DataTableFilter = PRDataTable.Filter;

function DataTableFrozenTBody({ className, ...props }: DataTableFrozenTBodyProps) {
    return <PRDataTable.FrozenTBody className={cn('sticky z-[2]', className)} {...props} />;
}

const DataTableRowEditor = PRDataTable.RowEditor;
const DataTableRowEditorInit = PRDataTable.RowEditorInit;
const DataTableRowEditorSave = PRDataTable.RowEditorSave;
const DataTableRowEditorCancel = PRDataTable.RowEditorCancel;
const DataTableRowExpansion = PRDataTable.RowExpansion;
const DataTableRowGroupHeader = PRDataTable.RowGroupHeader;
const DataTableRowGroupFooter = PRDataTable.RowGroupFooter;
const DataTableRowReorder = PRDataTable.RowReorder;
const DataTableRowToggle = PRDataTable.RowToggle;
const DataTableRowToggleIndicator = PRDataTable.RowToggleIndicator;
const DataTableSelection = PRDataTable.Selection;

export {
    DataTable,
    DataTableCell,
    DataTableCellEditor,
    DataTableCellEditorContent,
    DataTableCellEditorDisplay,
    DataTableColumnReorder,
    DataTableColumnReorderIndicatorDown,
    DataTableColumnReorderIndicatorUp,
    DataTableColumnReorderTarget,
    DataTableColumnResizeIndicator,
    DataTableColumnResizer,
    DataTableColumnToggle,
    DataTableEmptyTBody,
    DataTableExport,
    DataTableFilter,
    DataTableFooter,
    DataTableFrozenTBody,
    DataTableHeader,
    DataTableLoading,
    DataTablePagination,
    DataTableRow,
    DataTableRowEditor,
    DataTableRowEditorCancel,
    DataTableRowEditorInit,
    DataTableRowEditorSave,
    DataTableRowExpansion,
    DataTableRowGroupFooter,
    DataTableRowGroupHeader,
    DataTableRowReorder,
    DataTableRowToggle,
    DataTableRowToggleIndicator,
    DataTableSelection,
    DataTableSort,
    DataTableSortIndicator,
    DataTableSortOrder,
    DataTableTBody,
    DataTableTFoot,
    DataTableTFootCell,
    DataTableTFootRow,
    DataTableTHead,
    DataTableTHeadCell,
    DataTableTHeadRow,
    DataTableTHeadTitle,
    DataTableTable,
    DataTableTableContainer
};
