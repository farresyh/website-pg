<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * ADR-022 2026-12-04 addendum, decision 24: code outside a gateway's own
 * adapter never names it as a string. A gateway is the record's own (`gateway`,
 * `payment_gateway`) or `ChipGateway::KEY`, so a second gateway can't be
 * silently read as CHIP. Comments don't count (tokenised, not grepped).
 */
class NoChipLiteralOutsideItsAdapterTest extends TestCase
{
    /** Commands that only ever exercise CHIP, beside its adapter. */
    private const CHIP_EXTRA = [
        'app/Console/Commands/Smoke/',
        'app/Console/Commands/Testing/',
    ];

    /**
     * ADR-022 2026-12-11 Curlec addendum, decision 22: every gateway's key,
     * one per adapter folder under `Services/Payment/` (its name lowercased),
     * is quoted only inside that folder. A new gateway is covered by adding
     * its folder; nothing to remember here.
     */
    public function test_no_gateway_key_is_quoted_outside_its_own_adapter(): void
    {
        $root = dirname(__DIR__, 2);
        $folders = array_filter(glob("{$root}/app/Services/Payment/*", GLOB_ONLYDIR), fn (string $d) => basename($d) !== 'Fake');
        $this->assertContains('curlec', array_map(fn (string $d) => strtolower(basename($d)), $folders));

        foreach ($folders as $folder) {
            $key = strtolower(basename($folder));
            $allowed = ['app/Services/Payment/'.basename($folder).'/', ...($key === 'chip' ? self::CHIP_EXTRA : [])];
            $this->assertSame([], $this->quoted($key, $allowed), "Use the record's own gateway or the adapter's KEY, not '{$key}'.");
        }
    }

    /**
     * @param  list<string>  $allowed
     * @return list<string>
     */
    private function quoted(string $literal, array $allowed): array
    {
        $root = dirname(__DIR__, 2);
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/app")) as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || array_filter($allowed, fn (string $a) => str_starts_with($path, $a))) {
                continue;
            }
            foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && trim($token[1], '\'"') === $literal) {
                    $found[] = "{$path}:{$token[2]}";
                }
            }
        }

        return $found;
    }
}
