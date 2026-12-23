<?php

namespace App\Services\PartnerApplication;

/**
 * ADR-133 decision 2: one status spanning both stages of a reseller application. The screened
 * flow's `new` and `documents_submitted` were removed with it (2026-12-23 cleanup addendum).
 */
enum PartnerApplicationStatus: string
{
    case EmailPending = 'email_pending';
    case Invited = 'invited';
    /** ADR-133 2026-12-23 addendum, decision 6: a self-serve applicant pressed Pay; the account exists, unpaid. */
    case AwaitingPayment = 'awaiting_payment';
    case Approved = 'approved';
    case Declined = 'declined';

    /** Open = still holds `active_email`, so a second application for that email is refused. */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Approved, self::Declined], true);
    }
}
