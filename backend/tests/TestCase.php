<?php

namespace Tests;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateBranding;
use App\Models\BudgetEnvelope;
use App\Models\PlatformSettings;
use App\Support\MalaysiaTime;
use App\Support\OutboundUrlGuard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    /**
     * An outbound HTTP call a test did not fake is a bug: with a real key in
     * `backend/.env` it once sent real emails through production Plunk. Any
     * stray request now fails the test instead of leaving the machine.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        // The same for files: a test that closes a month builds a real month-end pack
        // (ADR-083 2026-11-25 addendum), and receipts are stored on these disks. On a
        // developer's machine they could point at the real bucket; never write there.
        Storage::fake(config('filesystems.accounting_disk'));
        Storage::fake(config('filesystems.wallet_receipts_disk'));
    }

    /**
     * The middle of last month, Malaysia time. A test that needs "last month"
     * must not use `now()->subMonth()`: on the 31st it overflows into the
     * current month ("31 Sep" is 1 Oct), and a UTC "now" on the last evening
     * of a month is already next month in Kuala Lumpur, where the payout and
     * the reports cut the month. Mid-month is safe on every day of the year.
     */
    protected function midLastMonth(): CarbonImmutable
    {
        return CarbonImmutable::now(MalaysiaTime::TIMEZONE)->subMonthNoOverflow()->startOfMonth()->addDays(14);
    }

    /**
     * Wave 3 S-3: `*.test` hostnames never resolve, so a test that saves
     * or delivers to a reseller webhook URL resolves every host to one
     * public address unless `$dns` maps it elsewhere.
     *
     * @param  array<string, list<string>>  $dns
     */
    protected function fakeOutboundDns(array $dns = []): void
    {
        $this->app->instance(
            OutboundUrlGuard::class,
            new OutboundUrlGuard(fn (string $host) => $dns[$host] ?? ['93.184.215.14']),
        );
    }

    /**
     * ADR-061: the single `is_primary` Affiliate — the fallback tenant
     * every non-`Host` code path resolves via `Affiliate::primary()`.
     * Tests never seed, so each test that exercises the platform's own
     * storefront creates it here. `firstOrCreate` on `is_primary` keeps a
     * second call in the same test idempotent without tripping the
     * nullable-unique index (the real primary stores `1`, everyone else
     * `NULL`).
     *
     * `membership_enabled` defaults true so the effective Membership gate
     * (`Affiliate::membershipEnabledEffective()`) reduces to the global
     * `PlatformSettings.membership_enabled` switch — the single control
     * every pre-ADR-061 Membership test was written against. Tests that
     * exercise the per-brand half of the dual switch pass it explicitly.
     */
    /**
     * ADR-153 decision 4: an admin-issued (marketing) voucher is charged to an
     * envelope at issue, and issuing is refused while none is set. A test that
     * issues one names the envelope first.
     */
    protected function marketingVoucherEnvelope(): BudgetEnvelope
    {
        $envelope = BudgetEnvelope::query()->firstOrCreate(['name' => 'Marketing Budget']);
        PlatformSettings::current()->update(['marketing_voucher_envelope_id' => $envelope->id]);

        return $envelope;
    }

    /** The primary brand's support WhatsApp number, the one Admin → Settings → Store edits. */
    protected function primaryBrandSupportPhone(?string $phone): void
    {
        AffiliateBranding::query()->updateOrCreate(
            ['affiliate_id' => $this->primaryAffiliate()->id],
            ['support_phone' => $phone, 'store_name' => 'PekanGame'],
        );
    }

    protected function primaryAffiliate(array $attributes = []): Affiliate
    {
        return Affiliate::query()->firstOrCreate(
            ['is_primary' => true],
            array_merge([
                'business_name' => 'Platform Owner',
                'markup_pct' => 0,
                'status' => 'active',
                'is_owned' => true,
                'membership_enabled' => true,
            ], $attributes),
        );
    }

    /**
     * ADR-121: act as an admin with active MFA who stepped up just now, so a
     * test of one of the dangerous actions (`mfa.stepup`) reaches the
     * controller. The step-up gate itself is tested in AdminMfaStepUpTest.
     */
    protected function actingAsSteppedUp(AdminUser $admin): AdminUser
    {
        $admin->forceFill(['mfa_required' => true, 'mfa_enabled' => true])->save();
        Sanctum::actingAs($admin);

        $this->withHeader('Referer', 'http://localhost:3000/')
            ->withSession(['mfa_stepup_at' => now()->timestamp]);

        return $admin;
    }
}
