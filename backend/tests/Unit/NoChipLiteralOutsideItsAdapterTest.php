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
        $this->assertSame([], $this->quoted('chip', self::ALLOWED), "Use the record's own gateway or ChipGateway::KEY, not 'chip'.");
    }

    /** ADR-022 2026-12-10 addendum: the same for HitPay, so its payout rules come from its declaration, never its name. */
    public function test_no_quoted_hitpay_outside_its_adapter(): void
    {
        $this->assertSame([], $this->quoted('hitpay', ['app/Services/Payment/HitPay/']), "Use the record's own gateway or HitPayGateway::KEY, not 'hitpay'.");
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
