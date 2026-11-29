<?php

namespace App\Listeners\Tracking;

use App\Events\OrderStatusUpdated;
use App\Services\Order\PaymentStatus;
use App\Services\Tracking\PurchaseEvent;
use App\Services\Tracking\TrackingDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * ADR-151 decision 8: rides `OrderStatusUpdated`, the one seam every Paid
 * writer goes through (CHIP webhook, reconciliation, settlement re-check,
 * voucher-covered checkout; joki orders included). It checks the current
 * state, not what changed, so it fires on later delivery-status updates
 * too; the dispatcher's unique key makes those no-ops. A reseller wallet
 * order is created Paid and never reaches here, and is excluded anyway.
 */
final class DispatchTrackingPurchase implements ShouldQueue
{
    public $queue = 'tracking';

    public function __construct(private readonly TrackingDispatcher $dispatcher) {}

    public function handle(OrderStatusUpdated $event): void
    {
        $order = $event->order;

        if ($order->payment_status !== PaymentStatus::Paid || $order->is_test || $order->wallet_reseller_id !== null) {
            return;
        }

        $this->dispatcher->dispatchPurchase(PurchaseEvent::SUBJECT_ORDER, $order->id, $order->affiliate);
    }
}
