<?php

namespace App\Models;

use App\Services\Notification\WhatsAppRecipient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-068 2026-11-29 addendum, decisions 2–4 and 9–10: one opt-in to one
 * message purpose on one brand, by email or by WhatsApp. A WhatsApp opt-in
 * exists only because the customer sent its keyword to the CS number, so we
 * never message a number that did not write first (ADR-116 decision 5).
 * STOP on WhatsApp ends every purpose at once (stopWhatsApp()); an email
 * row ends through its own unsubscribe link.
 *
 * Receipts are not here: their consent lives on `whatsapp_contacts`, whose
 * rules differ (START, `asked_order`, the phone/chat merge).
 */
class MessageSubscription extends Model
{
    public const PURPOSE_NIGHT_MARKET = 'night_market';

    /** `subject_id` is the membership. */
    public const PURPOSE_MEMBERSHIP_REMINDER = 'membership_reminder';

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const SOURCE_PAGE = 'page';

    public const SOURCE_MESSAGE = 'message';

    protected $fillable = [
        'purpose',
        'affiliate_id',
        'channel',
        'whatsapp_contact_id',
        'address',
        'subject_id',
        'source',
        'opted_in_at',
        'opted_out_at',
        'last_sent_week',
    ];

    protected $casts = [
        'subject_id' => 'integer',
        'opted_in_at' => 'datetime',
        'opted_out_at' => 'datetime',
    ];

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('opted_out_at');
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }

    public function whatsappContact(): BelongsTo
    {
        return $this->belongsTo(WhatsappContact::class);
    }

    public function isActive(): bool
    {
        return $this->opted_out_at === null;
    }

    /** Where a WhatsApp row's messages go: the contact's phone, else its privacy-id chat. */
    public function recipient(): ?WhatsAppRecipient
    {
        $contact = $this->whatsappContact;

        return match (true) {
            $contact?->phone !== null => WhatsAppRecipient::phone($contact->phone),
            $contact?->chat_id !== null => new WhatsAppRecipient(null, $contact->chat_id),
            default => null,
        };
    }

    /**
     * One STOP ends every WhatsApp purpose of this sender on every brand:
     * every contact row of its phone or chat.
     */
    public static function stopWhatsApp(?string $phone, ?string $chatId): void
    {
        $contactIds = WhatsappContact::matching($phone, $chatId)->pluck('id');

        if ($contactIds->isEmpty()) {
            return;
        }

        static::query()->active()->whereIn('whatsapp_contact_id', $contactIds)->update(['opted_out_at' => now()]);
    }

    /**
     * A contact merge (CustomerWhatsAppInboundService::tie()) moves the
     * merged rows' subscriptions to the kept row before deleting them. Where
     * the kept row already holds the same opt-in, one row stays: the earlier
     * opt-in, and a STOP on either wins (as the contact merge does).
     *
     * @param  iterable<int>  $fromContactIds
     */
    public static function moveToContact(iterable $fromContactIds, int $toContactId): void
    {
        foreach (static::query()->whereIn('whatsapp_contact_id', $fromContactIds)->get() as $row) {
            $kept = static::query()
                ->where('purpose', $row->purpose)
                ->where('affiliate_id', $row->affiliate_id)
                ->where('subject_id', $row->subject_id)
                ->where('whatsapp_contact_id', $toContactId)
                ->first();

            if ($kept === null) {
                $row->update(['whatsapp_contact_id' => $toContactId]);

                continue;
            }

            $kept->update([
                'opted_in_at' => min($kept->opted_in_at, $row->opted_in_at),
                'opted_out_at' => $kept->opted_out_at ?? $row->opted_out_at,
            ]);
            $row->delete();
        }
    }
}
