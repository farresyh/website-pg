<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * ADR-022 2026-12-04 addendum, decision 24: code outside CHIP's own adapter
 * never names CHIP as a string. A gateway is the record's own (`gateway`,
 * `payment_gateway`) or `ChipGateway::KEY`, so a second gateway can't be
 * silently read as CHIP. Comments don't count (tokenised, not grepped).
 */
class NoChipLiteralOutsideItsAdapterTest extends TestCase
{
    /** CHIP's own adapter, and commands that only ever exercise CHIP. */
    private const ALLOWED = [
        'app/Services/Payment/Chip/',
        'app/Console/Commands/Smoke/',
        'app/Console/Commands/Testing/',
    ];

    public function test_no_quoted_chip_outside_the_allow_list(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/app")) as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || array_filter(self::ALLOWED, fn (string $a) => str_starts_with($path, $a))) {
                continue;
            }
            foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && strtolower(trim($token[1], '\'"')) === 'chip') {
                    $found[] = "{$path}:{$token[2]}";
                }
            }
        }

        $this->assertSame([], $found, "Use the record's own gateway or ChipGateway::KEY, not 'chip'.");
    }
}
