<?php

namespace Tests\Support;

use App\Models\AdminUser;
use App\Models\AffiliateUser;
use App\Models\Campaign;
use App\Models\CampaignClipKolOk;
use App\Models\Clipper;
use App\Models\ClipperPlatformAccount;
use App\Services\Auth\AccountOwnerType;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\ClipTermsService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/** ADR-148 PR 4: a verified clipper, an open clip campaign and connected fake accounts. */
trait ClipFixtures
{
    use PromoCodeFixtures;

    private function clipper(string $name = 'Aina', string $language = 'en'): Clipper
    {
        $clipper = Clipper::query()->create([
            'display_name' => $name,
            'country' => 'MY',
            'language' => $language,
            'phone' => '+6012'.random_int(1000000, 9999999),
            'phone_normalized' => '6012'.random_int(1000000, 9999999),
            'date_of_birth' => '2000-01-01',
            'cross_border_consent_at' => now(),
        ]);
        $clipper->forceFill(['email_verified_at' => now()])->save();
        app(LedgerService::class)->openAccount(LedgerOwnerType::Clipper, $clipper->id);
        AffiliateUser::query()->create([
            'owner_type' => AccountOwnerType::Clipper->value,
            'owner_id' => $clipper->id,
            'name' => $name,
            'email' => Str::lower($name).'-'.$clipper->id.'@example.test',
            'password' => 'unused-password',
            'is_active' => true,
        ]);

        return $clipper;
    }

    private function actingAsClipper(Clipper $clipper): void
    {
        Sanctum::actingAs($clipper->login()->firstOrFail(), ['*'], 'affiliate');
    }

    /** @param  array<string, mixed>  $overrides */
    private function openCampaign(array $overrides = []): Campaign
    {
        $campaign = Campaign::query()->create(['affiliate_id' => $this->primaryAffiliate()->id, 'name' => 'KOL '.Str::random(4)]);
        (new CampaignClipKolOk)->forceFill(['campaign_id' => $campaign->id, 'path' => 'clips/kol-ok/x.png', 'original_name' => 'x.png', 'ok_on' => '2026-12-01'])->save();
        app(ClipTermsService::class)->save($campaign, [
            'title' => 'Best plays', 'kol_name' => 'KOL', 'brief' => 'Cut it.', 'source_links' => ['https://youtu.be/abc'],
            'hashtags' => ['#PekanGame'], 'platforms' => ['tiktok', 'youtube'], 'budget_sen' => 20_000, 'rate_per_1k_sen' => 200,
            'min_views' => 0, 'max_per_clip_sen' => 0,
            'is_open' => true, ...$overrides,
        ], AdminUser::factory()->superAdmin()->create());

        return $campaign->refresh();
    }

    private function connect(Clipper $clipper, string $platform = 'tiktok', ?string $externalId = null): ClipperPlatformAccount
    {
        return app(ClipperPlatformAccountService::class)->connect($clipper, $platform, $externalId ?? Str::uuid()->toString(), $clipper->display_name.' '.$platform, null);
    }

    /** A TikTok video ID posted at $at: TikTok keeps the posting time in the top 32 bits. */
    private function tiktokId(CarbonImmutable $at): string
    {
        return (string) (($at->getTimestamp() << 32) | random_int(1, 2_000_000_000));
    }

    private function tiktokLink(string $id, string $user = 'aina'): string
    {
        return "https://www.tiktok.com/@{$user}/video/{$id}";
    }
}
