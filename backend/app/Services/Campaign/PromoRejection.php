<?php

namespace App\Services\Campaign;

/**
 * ADR-118 decision 10 + V5: why a promo code was refused. A public code
 * gets a specific message about the code itself; anything about the
 * customer shares one message that never says which detail matched.
 */
enum PromoRejection: string
{
    case Invalid = 'invalid';
    case NotStarted = 'not_started';
    case Ended = 'ended';
    case Exhausted = 'exhausted';
    case NotApplicable = 'not_applicable';
    case NotNewCustomer = 'not_new_customer';
    case AlreadyUsed = 'already_used';
    case BelowMinimum = 'below_minimum';

    public function message(): string
    {
        return match ($this) {
            self::Invalid => 'This promo code is not valid.',
            self::NotStarted => 'This promo code has not started yet.',
            self::Ended => 'This promo code has ended.',
            self::Exhausted => 'This promo code has reached its limit.',
            self::NotApplicable => 'This promo code cannot be used for this item.',
            self::NotNewCustomer => 'This promo code is for new customers only, once per customer. If you have an unfinished payment, please try again in 30 minutes.',
            // ADR-158 decisions 4 and 25: an event promo is for everyone, once each.
            self::AlreadyUsed => 'You have already used this promo code. It is once per customer. If you have an unfinished payment, please try again in 30 minutes.',
            self::BelowMinimum => 'This order is below the minimum amount for this promo code.',
        };
    }
}
