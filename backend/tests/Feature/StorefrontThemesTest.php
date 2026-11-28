<?php

namespace Tests\Feature;

use App\Support\StorefrontThemes;
use Tests\TestCase;

/** ADR-150: the theme list generated from the storefront's themes. */
class StorefrontThemesTest extends TestCase
{
    public function test_the_list_offers_affiliates_every_theme_but_digital_architect(): void
    {
        $this->assertTrue(StorefrontThemes::exists('default'));
        $this->assertNotContains('default', StorefrontThemes::affiliateSelectable());
        $this->assertContains('black-gold', StorefrontThemes::affiliateSelectable());
        $this->assertNotContains('bumblebee-dark', StorefrontThemes::affiliateSelectable());
    }
}
