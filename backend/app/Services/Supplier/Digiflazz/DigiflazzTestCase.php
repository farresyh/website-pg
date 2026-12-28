<?php

namespace App\Services\Supplier\Digiflazz;

/** Digiflazz's own test transactions (ADR-030 decision 7): the customer number picks the answer. */
enum DigiflazzTestCase: string
{
    case Success = 'success';
    case Failed = 'failed';
    case PendingSuccess = 'pending_success';
    case PendingFailed = 'pending_failed';

    public function customerNo(): string
    {
        return match ($this) {
            self::Success => '087800001230',
            self::Failed => '087800001232',
            self::PendingSuccess => '087800001233',
            self::PendingFailed => '087800001234',
        };
    }
}
