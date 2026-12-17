<?php

namespace App\Http\Controllers;

use App\Models\PostbackLog;
use App\Services\GfRewards\PostbackReceiver;
use App\Support\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GF Rewards の成果通知を受ける（GET クエリ、または POST の JSON）。
 *
 * - URL の秘密の文字列と送信元 IP は VerifyPostbackSource で確かめる（WAF の IP 制限と二重）
 * - 応答は常に HTTP 200 と本文 0 / 1 / 2 だけ（空白・改行なし）
 * - 処理中の例外だけ 500 を返す（ASP がリトライする。最大計5回・10秒でタイムアウト）
 * - 署名の不一致・保留・確定後の状態の食い違い・短時間の大量受信は管理者にメールで知らせる（PostbackReceiver、送信はキュー）
 */
class PostbackController extends Controller
{
    public function gfRewards(Request $request, PostbackReceiver $receiver): Response
    {
        $params = $request->isMethod('post') ? $request->json()->all() : $request->query();
        $params = array_map(fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v), $params);

        $log = new PostbackLog([
            'provider' => 'gf_rewards',
            'method' => $request->method(),
            'ip_address' => ClientIp::forLog($request),
        ]);

        $outcome = $receiver->receive($log, $params);

        if ($outcome === null) {
            return response('error', 500)->header('Content-Type', 'text/plain');
        }

        return response((string) $outcome['response'], 200)->header('Content-Type', 'text/plain');
    }
}
