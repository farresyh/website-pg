<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-068 2026-11-29 addendum, decisions 9–11: one store for every opt-in
 * to a message purpose (Night Market now, membership reminders next), so
 * STOP is one update and a new purpose is a value, not a table.
 *
 * - A WhatsApp row points at the sender's `whatsapp_contacts` row, where
 *   one person's phone and privacy-id chat are joined; an email row keeps
 *   the lower-cased address.
 * - `subject_id` is never null (0 when the purpose has no subject), because
 *   MySQL treats NULLs as distinct in a unique key. Each channel has its own
 *   unique key; the other channel's column is null there, so it never
 *   collides.
 *
 * Expand–contract: `night_market_alerts` is copied keeping each id (the
 * signed Night Market unsubscribe links carry it) and stays until a later
 * release re-copies rows old code wrote during the deploy, then drops it.
 * `customer_notifications.message_subscription_id` lets a queued message be
 * re-checked against its opt-in at send time (decision 17).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->string('purpose', 30);
            $table->foreignId('affiliate_id')->constrained()->restrictOnDelete();
            $table->string('channel', 10);
            // Restrict: a contact merge moves its subscriptions first, so a delete that would orphan one fails loudly.
            $table->foreignId('whatsapp_contact_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('address', 191)->nullable();
            $table->unsignedBigInteger('subject_id')->default(0);
            $table->string('source', 20);
            $table->timestamp('opted_in_at');
            $table->timestamp('opted_out_at')->nullable();
            // Night Market only: the week (its Friday) the "it's open" email went for.
            $table->date('last_sent_week')->nullable();
            $table->timestamps();

            $table->unique(['purpose', 'affiliate_id', 'subject_id', 'whatsapp_contact_id'], 'msg_subs_whatsapp_unique');
            $table->unique(['purpose', 'affiliate_id', 'subject_id', 'address'], 'msg_subs_email_unique');
            $table->index('whatsapp_contact_id', 'msg_subs_contact_idx');
        });

        Schema::table('customer_notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('message_subscription_id')->nullable()->index();
        });

        $this->copyNightMarketAlerts();
    }

    public function down(): void
    {
        Schema::table('customer_notifications', function (Blueprint $table) {
            $table->dropIndex(['message_subscription_id']);
            $table->dropColumn('message_subscription_id');
        });

        Schema::dropIfExists('message_subscriptions');
    }

    /** Ids kept. A WhatsApp row's address (phone, else `@lid` chat) becomes its contact row. */
    private function copyNightMarketAlerts(): void
    {
        if (! Schema::hasTable('night_market_alerts')) {
            return;
        }

        foreach (DB::table('night_market_alerts')->orderBy('id')->get() as $alert) {
            $whatsapp = $alert->channel === 'whatsapp';

            DB::table('message_subscriptions')->insert([
                'id' => $alert->id,
                'purpose' => 'night_market',
                'affiliate_id' => $alert->affiliate_id,
                'channel' => $alert->channel,
                'whatsapp_contact_id' => $whatsapp ? $this->contactId($alert->address, $alert->opted_in_at) : null,
                'address' => $whatsapp ? null : $alert->address,
                'subject_id' => 0,
                'source' => $alert->source,
                'opted_in_at' => $alert->opted_in_at,
                'opted_out_at' => $alert->opted_out_at,
                'last_sent_week' => $alert->last_sent_week,
                'created_at' => $alert->created_at,
                'updated_at' => $alert->updated_at,
            ]);
        }
    }

    /** The sender wrote "NIGHT MARKET ON", so a contact row exists; one is created only as a fallback. */
    private function contactId(string $address, string $optedInAt): int
    {
        $column = str_contains($address, '@') ? 'chat_id' : 'phone';
        $id = DB::table('whatsapp_contacts')->where($column, $address)->value('id');

        return $id ?? DB::table('whatsapp_contacts')->insertGetId([
            $column => $address,
            'opted_in_at' => $optedInAt,
            'opt_in_source' => 'message',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
