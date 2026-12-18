<?php

namespace Tests\Unit;

use App\Services\Region\Region;
use App\Support\BrandIdentity;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Item 229: a link to a regional storefront page is built in one place,
 * `BrandIdentity::pageUrlAt()`, so a SG or PH customer is never sent to the
 * Malaysian page. Five hand-built `/membership` links existed and one (the
 * membership receipt) had lost the region. Comments don't count.
 */
class RegionalStoreLinksTest extends TestCase
{
    private const ALLOWED = ['app/Support/BrandIdentity.php'];

    private const REGIONAL_PAGE = '#(?<![\w/-])/(membership|night-market)(?![\w-])#';

    public function test_regional_pages_are_linked_only_through_brand_identity(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];

        foreach (['app', 'resources/views'] as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}")) as $file) {
                $path = substr($file->getPathname(), strlen($root) + 1);
                if ($file->getExtension() !== 'php' || in_array($path, self::ALLOWED, true)) {
                    continue;
                }
                foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                    if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)
                        && preg_match(self::REGIONAL_PAGE, $token[1]) === 1) {
                        $found[] = "{$path}:{$token[2]}";
                    }
                }
            }
        }

        $this->assertSame([], $found, 'Link a regional storefront page with BrandIdentity::pageUrlAt(), which adds the region.');
    }

    public function test_page_url_adds_the_region_and_malaysia_stays_at_the_root(): void
    {
        $this->assertSame('https://pekangame.com/membership', BrandIdentity::pageUrlAt('https://pekangame.com/', Region::MY, '/membership'));
        $this->assertSame('https://pekangame.com/sg/membership', BrandIdentity::pageUrlAt('https://pekangame.com', Region::SG, 'membership'));
        $this->assertSame('https://pekangame.com/ph/membership', BrandIdentity::pageUrlAt('https://pekangame.com', Region::PH, '/membership'));
    }

    public function test_store_address_names_the_region(): void
    {
        $brand = new BrandIdentity('PekanGame', null, 'https://pekangame.com');

        $this->assertSame('pekangame.com', $brand->storeAddress(Region::MY));
        $this->assertSame('pekangame.com/ph', $brand->storeAddress(Region::PH));
    }
}
