<?php

namespace App\Services\DigitalGift;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * デジタルギフト（パートナー企業専用API）。
 * 先方は送信元IPを IPv4 だけで制限するので、名前解決も IPv4 に固定して呼ぶ（IPv6 で出ると forbidden request になる）。
 */
class DigitalGiftClient
{
    /**
     * 受取先一覧（GET /brands）。疎通確認にも使う（200 ならアクセスキー・TOTP・IP がすべて正しい）。
     *
     * @return list<array<string, mixed>>
     */
    public function brands(): array
    {
        $response = $this->request()->get('/brands');
        $this->ensureSuccessful($response, 'GET /brands');

        return $response->json('brands') ?? [];
    }

    private function request(): PendingRequest
    {
        $config = config('poifo.digital_gift');

        if (empty($config['base_url']) || empty($config['access_key']) || empty($config['secret'])) {
            throw new RuntimeException('DIGITAL_GIFT_BASE_URL・DIGITAL_GIFT_ACCESS_KEY・DIGITAL_GIFT_SECRET を設定してください。');
        }

        return Http::baseUrl(rtrim($config['base_url'], '/'))
            ->acceptJson()
            ->timeout((int) $config['timeout'])
            ->withOptions(['force_ip_resolve' => 'v4'])
            ->withHeaders([
                'x-realpay-gift-api-access-key' => $config['access_key'],
                // TOTP は15秒で変わるので、リクエストごとに作り直す
                'x-realpay-gift-api-access-token' => Totp::generate(
                    (string) $config['secret'],
                    encoding: (string) $config['secret_encoding'],
                ),
            ]);
    }

    private function ensureSuccessful(Response $response, string $label): void
    {
        if ($response->successful()) {
            return;
        }

        $errors = $response->status() === 429 ? [] : (array) ($response->json('errors') ?? []);

        throw new RuntimeException(sprintf(
            'デジタルギフト %s が失敗しました: HTTP %d %s',
            $label,
            $response->status(),
            implode(' / ', $errors),
        ));
    }
}
