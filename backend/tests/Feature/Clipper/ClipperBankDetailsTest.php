<?php

namespace Tests\Feature\Clipper;

use App\Jobs\SendClipperEmailJob;
use App\Models\ClipperBankChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/** ADR-148 W2–W4: a clipper's legal name and payout bank, encrypted, audited, emailed on change. */
class ClipperBankDetailsTest extends TestCase
{
    use ClipFixtures;
    use RefreshDatabase;

    private const MY = [
        'legal_name' => 'Aina binti Ali', 'bank_name' => 'Maybank', 'bank_account_no' => '1234 5678 90',
        'bank_account_holder' => 'AINA BINTI ALI', 'bank_country' => 'my',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Bus::fake([SendClipperEmailJob::class]);
    }

    public function test_a_malaysian_bank_is_set_encrypted_and_audited_with_no_change_email(): void
    {
        $clipper = $this->clipper();
        $this->actingAsClipper($clipper);

        $this->putJson('/api/clipper/bank', [...self::MY, 'swift_bic' => 'IGNORED1'])
            ->assertOk()
            ->assertJsonPath('bank.bank_country', 'MY')
            ->assertJsonPath('bank.swift_bic', null)
            ->assertJsonPath('bank.bank_account_no', fn ($v) => ! str_contains($v, '1234567890'))
            ->assertJsonPath('min', 5000);

        $row = DB::table('clippers')->find($clipper->id);
        $this->assertStringNotContainsString('Maybank', $row->bank_name);
        $this->assertSame('1234567890', $clipper->refresh()->bank_account_no);
        $this->assertTrue($clipper->hasBankDetails());
        $this->assertNull(ClipperBankChange::query()->sole()->old_details);
        Bus::assertNotDispatched(SendClipperEmailJob::class);
        $this->assertArrayNotHasKey('bank_account_no', $clipper->toArray());
    }

    public function test_an_indonesian_bank_needs_a_swift_code_and_a_change_emails_the_clipper(): void
    {
        $clipper = $this->clipper();
        $this->actingAsClipper($clipper);
        $this->putJson('/api/clipper/bank', self::MY)->assertOk();

        $id = [...self::MY, 'bank_name' => 'BCA', 'bank_country' => 'ID'];
        $this->putJson('/api/clipper/bank', $id)->assertUnprocessable()->assertJsonValidationErrors('swift_bic');
        $this->putJson('/api/clipper/bank', [...$id, 'swift_bic' => 'CEN'])->assertUnprocessable()->assertJsonValidationErrors('swift_bic');

        $this->putJson('/api/clipper/bank', [...$id, 'swift_bic' => 'cenaidja'])
            ->assertOk()->assertJsonPath('bank.swift_bic', 'CENAIDJA')->assertJsonPath('min', 10000)->assertJsonPath('transfer_fee', 1468);

        $change = ClipperBankChange::query()->orderByDesc('id')->first();
        $this->assertSame('Maybank', $change->old_details['bank_name']);
        $this->assertSame('BCA', $change->new_details['bank_name']);
        Bus::assertDispatched(SendClipperEmailJob::class, fn ($job) => str_contains($job->copy['body'], 'BCA'));
    }

    public function test_the_same_details_again_change_nothing(): void
    {
        $clipper = $this->clipper();
        $this->actingAsClipper($clipper);
        $this->putJson('/api/clipper/bank', self::MY)->assertOk();
        $this->putJson('/api/clipper/bank', self::MY)->assertOk();

        $this->assertSame(1, ClipperBankChange::query()->count());
    }
}
