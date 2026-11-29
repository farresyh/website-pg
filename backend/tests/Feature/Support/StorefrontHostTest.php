<?php

namespace Tests\Feature\Support;

use App\Models\Affiliate;
use App\Models\AffiliateDomain;
use App\Services\Affiliate\AffiliateDomainStatus;
use App\Support\StorefrontHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-068 2026-11-29 addendum, decision 12: the one host → brand rule the
 * storefront middleware and every WhatsApp opt-in share.
 */
class StorefrontHostTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.storefront.primary_hosts' => ['pekangame.space'], 'services.storefront.url' => 'https://pekangame.com']);
        $this->primaryAffiliate();
    }

    private function domain(string $host, array $affiliate = [], array $domain = []): Affiliate
    {
        $brand = Affiliate::query()->create(['business_name' => 'Acme', 'markup_pct' => 0, 'status' => 'active', ...$affiliate]);
        AffiliateDomain::query()->create(['affiliate_id' => $brand->id, 'hostname' => $host, 'status' => AffiliateDomainStatus::Active, 'is_primary' => true, ...$domain]);

        return $brand;
    }

    public function test_the_primary_brand_answers_to_its_config_hosts_and_its_canonical_origin(): void
    {
        // The canonical origin is what a button puts in an opt-in, so it must resolve even if missing from the list.
        foreach (['pekangame.space', 'pekangame.com', 'https://PekanGame.com:443/night-market?x=1'] as $raw) {
            $resolved = StorefrontHost::resolve($raw);
            $this->assertTrue($resolved->brand->is(Affiliate::primary()), $raw);
            $this->assertNull($resolved->domain);
        }
    }

    public function test_an_active_custom_domain_resolves_and_anything_else_does_not(): void
    {
        $acme = $this->domain('acme.com');
        $this->assertTrue(StorefrontHost::resolve('acme.com')->brand->is($acme));
        $this->assertSame('acme.com', StorefrontHost::resolve('ACME.com')->host);

        $this->domain('gone.com', ['status' => 'inactive']);
        $this->domain('pending.com', [], ['status' => AffiliateDomainStatus::Pending]);

        foreach (['gone.com', 'pending.com', 'nobody.com', '', '   '] as $raw) {
            $this->assertNull(StorefrontHost::resolve($raw), $raw);
        }
    }

    public function test_a_canonical_origin_of_every_brand_resolves_back_to_it(): void
    {
        $acme = $this->domain('acme.com');

        foreach ([Affiliate::primary(), $acme] as $brand) {
            $this->assertTrue(StorefrontHost::resolve($brand->canonicalOrigin())->brand->is($brand));
        }
    }
}
