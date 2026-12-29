<?php

namespace Tests\Feature\Http\Controllers\Affiliate;

use App\Models\Affiliate;
use App\Models\AffiliateBankChange;
use App\Models\AffiliateUser;
use App\Services\Affiliate\AffiliateStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ADR-059 59c: the affiliate edits only its own contact details here;
 * `business_name` / `email` stay admin-controlled. The payout bank details:
 * AffiliateSignInAndBankCodeTest.
 */
class AffiliateProfileTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_BANK = ['bank_name' => 'CIMB', 'bank_account_no' => '99887766', 'bank_account_holder' => 'Acme Sdn Bhd'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*api.resend.com/*' => Http::response(['success' => true])]);
    }

    private function tokenFor(Affiliate $affiliate): string
    {
        $user = AffiliateUser::query()->create([
            'owner_type' => 'affiliate',
            'owner_id' => $affiliate->id,
            'name' => 'Staff',
            'email' => 'staff@acme.test',
            'password' => Hash::make('secret-password'),
            'is_active' => true,
        ]);

        return $user->createToken('affiliate')->plainTextToken;
    }

    private function affiliate(): Affiliate
    {
        return Affiliate::query()->create([
            'business_name' => 'Acme Resell',
            'email' => 'owner@acme.test',
            'markup_pct' => 10,
            'max_markup_pct' => 30,
            'status' => 'active',
        ]);
    }

    public function test_show_returns_the_affiliate_profile(): void
    {
        $affiliate = $this->affiliate();
        $affiliate->forceFill(['bank_name' => 'Maybank', 'bank_account_no' => '1234', 'bank_account_holder' => 'Acme Sdn Bhd'])->save();

        $this->withToken($this->tokenFor($affiliate))->getJson('/api/affiliate/profile')
            ->assertOk()
            ->assertJsonPath('business_name', 'Acme Resell')
            ->assertJsonPath('email', 'owner@acme.test')
            ->assertJsonPath('bank_name', 'Maybank');
    }

    public function test_update_saves_the_contact_fields_without_a_code(): void
    {
        $affiliate = $this->affiliate();

        $this->withToken($this->tokenFor($affiliate))->putJson('/api/affiliate/profile', [
            'contact_name' => 'Ali',
            'phone' => '+60123456789',
        ])->assertOk()->assertJsonPath('contact_name', 'Ali');

        $this->assertDatabaseHas('affiliates', ['id' => $affiliate->id, 'contact_name' => 'Ali', 'phone' => '+60123456789']);
    }

    public function test_update_cannot_change_business_name_or_email(): void
    {
        $affiliate = $this->affiliate();

        $this->withToken($this->tokenFor($affiliate))->putJson('/api/affiliate/profile', [
            'business_name' => 'Hacked Name',
            'email' => 'attacker@evil.test',
        ])->assertOk();

        $this->assertDatabaseHas('affiliates', [
            'id' => $affiliate->id,
            'business_name' => 'Acme Resell',
            'email' => 'owner@acme.test',
        ]);
    }

    /** ADR-159: the bank details have their own route behind a code; this one must not be a way round it. */
    public function test_the_contact_form_refuses_bank_details(): void
    {
        $affiliate = $this->affiliate();

        $this->withToken($this->tokenFor($affiliate))->putJson('/api/affiliate/profile', [...self::NEW_BANK, 'phone' => '+60111'])
            ->assertUnprocessable()->assertJsonValidationErrors(['bank_name', 'bank_account_no', 'bank_account_holder']);

        $this->assertDatabaseHas('affiliates', ['id' => $affiliate->id, 'bank_name' => null, 'phone' => null]);
    }

    /** RES-5: a deactivated affiliate's portal is read-only, the bank details included. */
    public function test_a_deactivated_affiliate_cannot_change_anything(): void
    {
        $affiliate = $this->affiliate();
        $token = $this->tokenFor($affiliate);
        $affiliate->update(['status' => AffiliateStatus::Inactive]);

        $this->withToken($token)->getJson('/api/affiliate/profile')->assertOk()->assertJsonPath('writable', false);
        $this->withToken($token)->putJson('/api/affiliate/profile', ['phone' => '+60111'])->assertForbidden();
        $this->withToken($token)->putJson('/api/affiliate/profile/bank', self::NEW_BANK)->assertForbidden()->assertJsonMissingPath('code');

        $this->assertDatabaseHas('affiliates', ['id' => $affiliate->id, 'bank_name' => null, 'phone' => null]);
        $this->assertSame(0, AffiliateBankChange::query()->count());
    }
}
