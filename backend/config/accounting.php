<?php

/*
 * ADR-083 2026-12-29 addendum, decision 15: above these sizes the work leaves the web request (30 s of PHP
 * time) for the background lane (300 s). Each is reached in roughly 5 to 10 s, so ordinary months stay in the request.
 */
return [
    'request_limits' => [
        // Paid orders in all: the Monthly Summary, the Overview and the close.
        'orders' => 60_000,
        // Lines in one Transaction Register export.
        'export_rows' => 25_000,
        // Frozen lines in one KOL statement.
        'statement_lines' => 5_000,
    ],
];
