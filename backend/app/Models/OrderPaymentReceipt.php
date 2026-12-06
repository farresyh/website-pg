<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-116 2026-12-06 addendum, decision 12: the order payment receipt's own
 * record, one per order, apart from the WhatsApp outbox
 * (`customer_notifications`), whose readers would take an email row for a
 * WhatsApp message. Written inside the transaction that makes the order
 * Paid (second addendum, B); `SendOrderPaymentReceiptJob` sends it.
 */
class OrderPaymentReceipt extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /** Eloquent never reads a DB default back after an insert. */
    protected $attributes = ['after_failure' => false, 'status' => self::STATUS_QUEUED, 'attempts' => 0];

    protected $fillable = ['order_id', 'email', 'after_failure', 'status', 'attempts', 'error', 'sent_at'];

    protected $casts = [
        'after_failure' => 'boolean',
        'attempts' => 'integer',
        'sent_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
