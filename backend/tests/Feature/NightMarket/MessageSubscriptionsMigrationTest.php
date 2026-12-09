<?php

namespace Tests\Feature\NightMarket;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * ADR-068 2026-11-29 addendum, decision 11: prod's Night Market opt-ins (5
 * on 2026-11-29) move into `message_subscriptions` with their ids kept (the
 * signed unsubscribe links carry them), and a WhatsApp row's address becomes
 * the sender's contact row.
 */
class MessageSubscriptionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_old_table_is_gone(): void
    {
        $this->assertFalse(Schema::hasTable('night_market_alerts'));
    }

    public function test_night_market_opt_ins_move_with_their_ids_and_contacts(): void
    {
        $migration = require database_path('migrations/2026_11_30_100000_create_message_subscriptions_table.php');
        $migration->down();
        // The table was dropped in 2026_12_10 (the contract step); recreate it to replay the copy.
        (require database_path('migrations/2026_11_29_120000_create_night_market_alerts_table.php'))->up();

        $brand = $this->primaryAffiliate()->id;
        $contact = DB::table('whatsapp_contacts')->insertGetId(['phone' => '60123456789', 'opted_in_at' => '2026-11-28 12:00:00', 'opt_in_source' => 'message', 'created_at' => now(), 'updated_at' => now()]);
        $row = fn (int $id, string $channel, string $address, ?string $out = null) => [
            'id' => $id, 'affiliate_id' => $brand, 'channel' => $channel, 'address' => $address, 'source' => $channel === 'email' ? 'page' : 'message',
            'opted_in_at' => '2026-11-28 12:00:00', 'opted_out_at' => $out, 'last_sent_week' => null, 'created_at' => '2026-11-28 12:00:00', 'updated_at' => '2026-11-28 12:00:00',
        ];
        DB::table('night_market_alerts')->insert([
            $row(3, 'email', 'a@example.com'),
            $row(5, 'whatsapp', '60123456789'),
            $row(8, 'whatsapp', '777@lid', '2026-11-29 01:00:00'),
        ]);

        $migration->up();

        $subs = DB::table('message_subscriptions')->orderBy('id')->get();
        $this->assertSame([3, 5, 8], $subs->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(['night_market'], $subs->pluck('purpose')->unique()->values()->all());
        $this->assertSame('a@example.com', $subs[0]->address);
        $this->assertNull($subs[0]->whatsapp_contact_id);
        $this->assertSame($contact, (int) $subs[1]->whatsapp_contact_id);
        $this->assertNull($subs[1]->address);
        // A sender with no contact row gets one, so the opt-in is not lost.
        $this->assertSame('777@lid', DB::table('whatsapp_contacts')->where('id', $subs[2]->whatsapp_contact_id)->value('chat_id'));
        $this->assertSame('2026-11-29 01:00:00', $subs[2]->opted_out_at);
        // Expand–contract: the old table stays for the next release to drain.
        $this->assertSame(3, DB::table('night_market_alerts')->count());
    }
}
