<?php

namespace App\Services\CsAssistant;

use App\Models\CsAssistantSettings;

/**
 * ADR-136 decisions 6 and 7, in code rather than in the prompt: what an
 * order's state means for the reply. A forced handover is applied by
 * CsAnswerer whatever the model says, so a failed or late order always
 * reaches a person.
 */
final readonly class CsOrderSituation
{
    public const FAILED = 'order_failed';

    public const LATE = 'late';

    /** The customer says they paid, the order says otherwise: only staff can look at the gateway. */
    public const PAYMENT_CLAIMED = 'payment_claimed';

    private function __construct(
        public string $situation,
        public ?string $forcedHandover,
        public string $guidance,
    ) {}

    /**
     * @param  array{payment_status: string, delivery_status: string, minutes_since_paid?: int|null, expected_minutes?: int|null, package?: string|null, game?: string|null}  $facts
     */
    public static function of(array $facts): self
    {
        $settings = CsAssistantSettings::current();
        $reassure = $settings->reassure_minutes;
        $limit = (int) ($facts['expected_minutes'] ?? $settings->handover_minutes);
        $minutes = (int) ($facts['minutes_since_paid'] ?? 0);

        // The money may have left the customer's bank whatever the order says, so a claim of it is never argued with.
        if ($facts['payment_status'] !== 'paid') {
            $claimed = 'If the customer says they paid, or that money left their account, hand over with reason '.self::PAYMENT_CLAIMED.' and ask them not to pay again until the team replies. Otherwise ';

            return $facts['payment_status'] === 'failed'
                ? new self('payment_failed', null, $claimed.'say the payment for this order did not complete, so it will not be processed. Then ask them to message here, and not pay again, if money already left their account; if it did not, they can place a new order.')
                : new self('payment_pending', null, $claimed.'say the payment for this order is not confirmed yet, that the order starts by itself once it is, and not to pay twice for it.');
        }

        return match ($facts['delivery_status']) {
            'failed', 'partially_delivered' => new self('failed', self::FAILED,
                'This order failed. Tell the customer the team has been told and will reply in this chat.'),
            'delivered' => new self('delivered', null,
                'This order was delivered. If the customer says it did not arrive, first check the approved knowledge for an explanation (for example a first-top-up bonus that applies once per account) and answer with it; hand over with reason not_received only if no entry explains it or the customer still says it is missing.'),
            default => match (true) {
                $minutes > $limit => new self('late', self::LATE,
                    'This paid order is past its expected delivery time. Tell the customer the team has been told and will reply in this chat.'),
                $minutes >= $reassure => new self('delayed', null,
                    "This order was paid {$minutes} minutes ago and is still being processed. Acknowledge the delay, say it is being processed, and ask the customer to message again if it has not arrived within the next 15 minutes. Do not hand over."),
                default => new self('processing', null,
                    "This order was paid {$minutes} minutes ago and is being processed; most orders arrive within a few minutes. Reassure the customer. Do not hand over."),
            },
        };
    }
}
