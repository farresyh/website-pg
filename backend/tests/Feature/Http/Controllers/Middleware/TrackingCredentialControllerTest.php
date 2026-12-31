<?php

namespace Tests\Feature\Http\Controllers\Middleware;

use App\Http\Controllers\SeoController;
use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\TrackingContext;
use App\Models\TrackingCredential;
use App\Services\Tracking\TrackingContextRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * ADR-151 decision 14: owned brands' server-side tracking secrets under
 * /middleware. Stored encrypted, never returned, owned brands only.
 */
class TrackingCredentialControllerTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): AdminUser
    {
        return $this->actingAsSteppedUp(AdminUser::factory()->superAdmin()->create());
    }

    public function test_secrets_are_stored_encrypted_and_only_their_last_four_are_shown(): void
    {
        $this->admin();
        $brand = $this->primaryAffiliate();

        $response = $this->putJson("/api/middleware/tracking/{$brand->id}", ['ga4_api_secret' => 'abcdSECRET1234', 'meta_capi_token' => 'EAAG-token-9876'])->assertOk();

        $response->assertJsonPath('secrets.ga4_api_secret', ['set' => true, 'last4' => '1234']);
        $response->assertJsonPath('secrets.tiktok_events_token', ['set' => false, 'last4' => null]);
        $this->assertStringNotContainsString('abcdSECRET1234', $response->getContent());
        $this->assertNotSame('abcdSECRET1234', DB::table('tracking_credentials')->value('ga4_api_secret'));
        $this->assertSame('abcdSECRET1234', TrackingCredential::query()->sole()->ga4_api_secret);

        $list = $this->getJson('/api/middleware/tracking')->assertOk();
        $this->assertStringNotContainsString('EAAG-token-9876', $list->getContent());
    }

    public function test_a_key_left_out_is_kept_and_a_key_sent_empty_is_cleared(): void
    {
        $this->admin();
        $brand = $this->primaryAffiliate();
        $this->putJson("/api/middleware/tracking/{$brand->id}", ['ga4_api_secret' => 'keep-me-1', 'meta_capi_token' => 'clear-me-2'])->assertOk();

        $this->putJson("/api/middleware/tracking/{$brand->id}", ['meta_capi_token' => ''])->assertOk();

        $credentials = TrackingCredential::query()->sole();
        $this->assertSame('keep-me-1', $credentials->ga4_api_secret);
        $this->assertNull($credentials->meta_capi_token);
    }

    /** ADR-151 2026-12-31 addendum, H3. */
    public function test_the_hashed_contact_switch_is_off_until_turned_on_and_other_saves_leave_it_alone(): void
    {
        $this->admin();
        $brand = $this->primaryAffiliate();
        $this->putJson("/api/middleware/tracking/{$brand->id}", ['meta_capi_token' => 'token-1'])->assertOk()->assertJsonPath('send_hashed_contact', false);

        $this->putJson("/api/middleware/tracking/{$brand->id}", ['send_hashed_contact' => true])->assertOk()->assertJsonPath('send_hashed_contact', true);
        $from = TrackingCredential::query()->sole()->hashed_contact_from;
        $this->travel(1)->minutes();
        $this->putJson("/api/middleware/tracking/{$brand->id}", ['meta_capi_token' => 'token-2', 'send_hashed_contact' => true])->assertOk()->assertJsonPath('send_hashed_contact', true);
        $this->assertTrue($from->equalTo(TrackingCredential::query()->sole()->hashed_contact_from));
        $this->putJson("/api/middleware/tracking/{$brand->id}", ['send_hashed_contact' => false])->assertOk()->assertJsonPath('send_hashed_contact', false);
        $this->putJson("/api/middleware/tracking/{$brand->id}", ['send_hashed_contact' => 'maybe'])->assertStatus(422);
    }

    public function test_an_affiliate_brand_cannot_hold_server_side_secrets(): void
    {
        $this->admin();
        $this->primaryAffiliate();
        $affiliate = Affiliate::query()->create(['business_name' => 'Third Party', 'markup_pct' => 5, 'status' => 'active', 'is_owned' => false]);

        $this->putJson("/api/middleware/tracking/{$affiliate->id}", ['ga4_api_secret' => 'nope'])->assertStatus(422);
        $this->assertSame(0, TrackingCredential::query()->count());
        $this->assertNotContains($affiliate->id, collect($this->getJson('/api/middleware/tracking')->json())->pluck('affiliate_id')->all());
    }

    public function test_an_affiliate_customers_ip_and_cookie_ids_are_never_kept(): void
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'Third Party', 'markup_pct' => 5, 'status' => 'active', 'is_owned' => false]);

        app(TrackingContextRecorder::class)->record($affiliate, 'order', 1, ['fbp' => 'fb.1.1.2'], Request::create('/'));

        $this->assertSame(0, TrackingContext::query()->count());
    }

    /** ADR-151 decision 15: Clarity is set per owned brand here and reaches only that owned brand's storefront. */
    public function test_the_clarity_id_is_set_here_and_served_only_for_an_owned_brand(): void
    {
        $this->admin();
        $brand = $this->primaryAffiliate();

        $this->putJson("/api/middleware/tracking/{$brand->id}", ['clarity_project_id' => 'abc123xyz'])
            ->assertOk()
            ->assertJsonPath('clarity_project_id', 'abc123xyz');
        $this->getJson('/api/catalog/seo/settings')->assertOk()->assertJsonPath('clarity_project_id', 'abc123xyz');

        $this->putJson("/api/middleware/tracking/{$brand->id}", ['clarity_project_id' => "x');alert(1)//"])->assertStatus(422);

        // A brand that stops being owned stops serving it, even with the ID still stored.
        $brand->update(['is_owned' => false]);
        SeoController::forgetCache($brand->id);
        $this->getJson('/api/catalog/seo/settings')->assertOk()->assertJsonPath('clarity_project_id', null);
    }
}
