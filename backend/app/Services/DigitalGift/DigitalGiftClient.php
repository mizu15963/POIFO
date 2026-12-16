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

    /**
     * 購入IDを作る（POST /purchases）。額面・受取先は作った後に変えられない。
     *
     * @param  list<int>  $prices
     * @param  list<string>  $brands
     */
    public function createPurchase(array $prices, array $brands, string $name, string $issuer, string $requestId): string
    {
        $response = $this->request()
            ->withHeaders(['x-realpay-gift-api-request-id' => $requestId])
            ->post('/purchases', [
                'prices' => array_values($prices),
                'name' => $name,
                'issuer' => $issuer,
                'brands' => array_values($brands),
                // 組み合わせられない額面と受取先があっても作る。その額面のギフトでは、その受取先が出ないだけ
                // （例: 銀行振込・セブン銀行ATM は4,000円から。500円のギフトでは選べない）。2026-12-17
                'is_strict' => false,
            ]);
        $this->ensureSuccessful($response, 'POST /purchases');

        return (string) $response->json('purchase.id');
    }

    /**
     * ギフトを1件発行する（POST /purchases/{id}/gifts）。結果の見方は GiftIssuer が決めるので、応答をそのまま返す。
     * タイムアウト・通信断は Illuminate\Http\Client\ConnectionException になる。
     */
    public function issueGift(string $purchaseId, int $price, string $requestId): Response
    {
        return $this->request()
            ->withHeaders(['x-realpay-gift-api-request-id' => $requestId])
            ->withQueryParameters(['show_resource_id' => 1])
            ->post('/purchases/'.rawurlencode($purchaseId).'/gifts', ['price' => $price]);
    }

    /**
     * 発行時のリクエストIDで発行済みのギフトを探す（GET /purchases/{id}/gifts?request_id=）。
     * 通信断・409・503 のあとに、発行されたかを確かめて回収するのに使う。リクエストIDはヘッダーに入れない（入れると 409）。
     */
    public function findGift(string $purchaseId, string $requestId): Response
    {
        return $this->request()->get('/purchases/'.rawurlencode($purchaseId).'/gifts', [
            'request_id' => $requestId,
            'show_resource_id' => 1,
        ]);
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
