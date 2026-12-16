<?php

namespace Tests\Unit;

use App\Services\DigitalGift\Totp;
use PHPUnit\Framework\TestCase;

class DigitalGiftTotpTest extends TestCase
{
    /** RFC 6238 付録Bのテスト値（SHA256・30秒・8桁、鍵は ASCII の 32 バイト） */
    public function test_matches_rfc6238_sha256_vectors(): void
    {
        $secret = '12345678901234567890123456789012';

        foreach ([59 => '46119246', 1111111109 => '68084774', 1234567890 => '91819424', 2000000000 => '90698825'] as $time => $expected) {
            $this->assertSame($expected, Totp::generate($secret, $time, step: 30, encoding: 'raw'));
        }
    }

    public function test_base32_secret_gives_same_code_as_raw(): void
    {
        // 'GEZDGNBVGY3TQOJQ' は ASCII '1234567890' の Base32
        $this->assertSame(
            Totp::generate('1234567890', 1_700_000_000, encoding: 'raw'),
            Totp::generate('GEZDGNBVGY3TQOJQ', 1_700_000_000),
        );
    }

    public function test_code_changes_every_15_seconds_and_has_8_digits(): void
    {
        $a = Totp::generate('GEZDGNBVGY3TQOJQ', 1_700_000_010);
        $this->assertSame($a, Totp::generate('GEZDGNBVGY3TQOJQ', 1_700_000_024));
        $this->assertNotSame($a, Totp::generate('GEZDGNBVGY3TQOJQ', 1_700_000_025));
        $this->assertMatchesRegularExpression('/^\d{8}$/', $a);
    }
}
