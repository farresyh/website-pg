<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-116 decision 5 and its 2026-11-01 addendum: one WhatsApp sender's
 * opt-in state, keyed by phone, by privacy-id chat (`…@lid`), or both.
 * Written only by CustomerWhatsAppInboundService. Rows are merged only when
 * OpenWA proves the chat is the phone (2026-11-03 addendum); otherwise, when a
 * phone and a chat each have a row, STOP on either wins.
 *
 * Second 2026-11-26 addendum: an `asked_order` row is a checkout number opted
 * in because someone named its order; it becomes an ordinary opt-in once its
 * owner writes. Reads go through knows() / receivesReceipts(), which drop such
 * rows while the platform switch is off, so every reader follows the brake.
 */
class WhatsappContact extends Model
{
    /** Wrote to us: a direct message, STOP or START. */
    public const SOURCE_MESSAGE = 'message';

    /** OpenWA proved a hidden chat is this phone (2026-11-03 addendum). */
    public const SOURCE_LID_MATCH = 'lid_match';

    /** A checkout number someone else asked about; it never wrote to us. Fits varchar(20). */
    public const SOURCE_ASKED_ORDER = 'asked_order';

    protected $fillable = [
        'phone',
        'chat_id',
        'opted_in_at',
        'opt_in_source',
        'opt_in_order_id',
        'explained_at',
        'opted_out_at',
    ];

    protected $casts = [
        'opted_in_at' => 'datetime',
        'opted_out_at' => 'datetime',
        'explained_at' => 'datetime',
        'opt_in_order_id' => 'integer',
    ];

    /** The order someone asked about that opted this checkout number in (`asked_order` rows). */
    public function askedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'opt_in_order_id');
    }

    /** Has this phone or chat ever written to us (opted in or out), or been opted in by its order? */
    public static function knows(?string $phone, ?string $chatId): bool
    {
        return static::readable($phone, $chatId)->exists();
    }

    /** Known, and no matching row has said STOP: may receive receipts and joki progress. */
    public static function receivesReceipts(?string $phone, ?string $chatId): bool
    {
        $rows = static::readable($phone, $chatId)->get(['opted_out_at']);

        return $rows->isNotEmpty() && $rows->every(fn (self $row) => $row->opted_out_at === null);
    }

    /** Every row for this phone or chat, whatever its source: for writers. @return Builder<self> */
    public static function matching(?string $phone, ?string $chatId): Builder
    {
        return static::query()->where(function (Builder $query) use ($phone, $chatId) {
            $query->whereRaw('1 = 0');
            if ($phone !== null) {
                $query->orWhere('phone', $phone);
            }
            if ($chatId !== null) {
                $query->orWhere('chat_id', $chatId);
            }
        });
    }

    /** The rows readers may see: an `asked_order` row only while the switch is on (decision 6). @return Builder<self> */
    private static function readable(?string $phone, ?string $chatId): Builder
    {
        return static::matching($phone, $chatId)
            ->unless(PlatformSettings::current()->opt_in_checkout_on_order_message, fn (Builder $query) => $query->where('opt_in_source', '!=', self::SOURCE_ASKED_ORDER));
    }
}
