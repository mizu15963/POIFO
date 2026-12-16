<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DigitalGiftClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'poifo.digital_gift.base_url' => 'https://demo.digital-gift.jp/api/partner',
            'poifo.digital_gift.access_key' => str_repeat('a', 40),
            'poifo.digital_gift.secret' => 'GEZDGNBVGY3TQOJQ',
            'poifo.digital_gift.secret_encoding' => 'base32',
        ]);
    }

    public function test_brands_command_sends_access_key_and_totp(): void
    {
        Http::fake([
            'demo.digital-gift.jp/api/partner/brands' => Http::response(['brands' => [
                ['code' => 'amazon', 'name' => 'Amazonギフトカード', 'price' => ['type' => 'range', 'range' => ['min' => 1, 'max' => 500000], 'enums' => []]],
                ['code' => 'paypay', 'name' => 'PayPayマネーライト', 'price' => ['type' => 'enums', 'range' => ['min' => 0, 'max' => 0], 'enums' => [500, 1000]]],
            ]]),
        ]);

        $this->artisan('digital-gift:brands')
            ->expectsOutputToContain('受取先 2 件')
            ->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://demo.digital-gift.jp/api/partner/brands'
            && $r->header('x-realpay-gift-api-access-key')[0] === str_repeat('a', 40)
            && preg_match('/^\d{8}$/', $r->header('x-realpay-gift-api-access-token')[0]) === 1);
    }

    public function test_brands_command_shows_partner_error(): void
    {
        Http::fake([
            '*' => Http::response(['errors' => ['forbidden request']], 400),
        ]);

        $this->expectExceptionMessage('HTTP 400 forbidden request');
        $this->artisan('digital-gift:brands');
    }

    public function test_requires_settings(): void
    {
        config(['poifo.digital_gift.secret' => null]);

        $this->expectExceptionMessage('DIGITAL_GIFT_SECRET');
        $this->artisan('digital-gift:brands');
    }
}
