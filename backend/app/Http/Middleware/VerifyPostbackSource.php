<?php

namespace App\Http\Middleware;

use App\Models\PostbackLog;
use App\Services\Alerts\AdminAlerter;
use App\Support\ClientIp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * 成果通知の受信口で、URL の秘密の文字列と送信元 IP を確かめる（WAF ではパスごとの IP 制限をしないので、これが唯一の IP 制限）。
 * 秘密の文字列と IP 許可リストは受け口（ASP）ごと（config poifo.postback.sources）。ルートで
 * `VerifyPostbackSource::class.':adtrack'` のように受け口を渡す（GF Rewards の IP から AD.TRACK の受け口を叩けないように）。
 * 通らなかったリクエストも postback_logs に残し、管理者に知らせる。応答は 404（受信口の存在を見せない）。
 */
class VerifyPostbackSource
{
    public function __construct(private AdminAlerter $alerter) {}

    public function handle(Request $request, Closure $next, string $source = 'gf_rewards'): Response
    {
        $expected = (string) config("poifo.postback.sources.{$source}.path_token");
        $given = (string) $request->route('token');

        if ($expected === '' || ! hash_equals($expected, $given)) {
            return $this->deny($request, $source, 'invalid_path', '成果通知の受信URLに誤ったパスでアクセスがありました');
        }

        if (! $this->ipAllowed($source, ClientIp::trusted($request))) {
            return $this->deny($request, $source, 'ip_denied', '許可していない送信元IPから成果通知が届きました');
        }

        return $next($request);
    }

    private function ipAllowed(string $source, ?string $ip): bool
    {
        $allowed = (array) config("poifo.postback.sources.{$source}.allowed_ips", []);

        if ($allowed === []) {
            // 設定漏れで素通しにならないよう、本番では全て拒否する
            return ! app()->isProduction();
        }

        return $ip !== null && IpUtils::checkIp($ip, $allowed);
    }

    private function deny(Request $request, string $source, string $result, string $title): Response
    {
        $params = $request->isMethod('post') ? (array) $request->json()->all() : $request->query();
        $params = array_map(fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v), $params);
        $ip = ClientIp::forLog($request);

        PostbackLog::create([
            'provider' => $source,
            'method' => $request->method(),
            'ip_address' => $ip,
            'params' => $params,
            'cv_id' => isset($params['cv_id']) ? substr((string) $params['cv_id'], 0, 128) : null,
            'result' => $result,
        ]);

        $this->alerter->notify('postback.'.$result, $title, ['受け口' => $source, '送信元IP' => $ip, 'メソッド' => $request->method()]);

        return response('', 404);
    }
}
