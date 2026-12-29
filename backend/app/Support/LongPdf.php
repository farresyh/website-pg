<?php

namespace App\Support;

use Closure;
use Dompdf\Frame;
use Illuminate\Contracts\View\View;
use LogicException;

/**
 * A PDF with a list of any length. dompdf holds a whole document's layout in
 * memory, so a long list is laid out a batch at a time on one canvas. Every
 * page of a batch is drawn but its last, which may be only partly full: the
 * next batch starts there, from that page's first row. The pages come out as
 * if laid out in one go.
 *
 * The view marks each row `<tr data-line="{{ $index }}">` with the key it is
 * given, and fixes its column widths when `$long`, or each batch would size
 * its own.
 */
final class LongPdf
{
    /** A list this short is one ordinary document. */
    public const BATCH = 200;

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  Closure(array<int, array<string, mixed>> $rows, bool $first, bool $last, bool $long): View  $view
     */
    public static function render(array $rows, Closure $view, int $batch = self::BATCH): string
    {
        $total = count($rows);
        $canvas = null;
        $first = true;
        $at = 0;
        $size = $batch;

        while (true) {
            $last = $at + $size >= $total;
            $pdf = app('dompdf');
            if ($canvas !== null) {
                $pdf->setCanvas($canvas);
                $pdf->getFontMetrics()->setCanvas($canvas);
            }

            $next = null;
            if (! $last) {
                $pdf->setCallbacks([['event' => 'begin_page_render', 'f' => function (Frame $page) use (&$next, &$first): void {
                    if ($page->get_next_sibling() !== null) {
                        $first = false;
                    } else {
                        $next = self::firstRow($page);
                        $page->get_style()->set_used('visibility', 'hidden');
                    }
                }]]);
            }

            $pdf->loadHtml($view(array_slice($rows, $at, $size, true), $first, $last, $total > $batch)->render());
            $pdf->render();
            $canvas = $pdf->getCanvas();

            if ($last) {
                return (string) $pdf->output();
            }
            if ($next === null) {
                throw new LogicException('A long PDF page has no marked row to go on from.');
            }

            // Rows that do not reach a second page were not drawn: take more of them.
            $size = $next === $at ? $size * 2 : $batch;
            $at = $next;
        }
    }

    private static function firstRow(Frame $page): ?int
    {
        foreach ($page->get_subtree() as $frame) {
            $node = $frame->get_node();
            if ($node instanceof \DOMElement && $node->hasAttribute('data-line')) {
                return (int) $node->getAttribute('data-line');
            }
        }

        return null;
    }
}
