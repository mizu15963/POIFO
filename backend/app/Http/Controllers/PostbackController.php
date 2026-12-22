<?php

namespace App\Http\Controllers;

use App\Models\PostbackLog;
use App\Services\AdTrack\KickbackHandler;
use App\Services\AdTrack\KickbackReceiver;
use App\Services\Afb\PostbackHandler as AfbPostbackHandler;
use App\Services\Afb\PostbackReceiver as AfbPostbackReceiver;
use App\Services\GfRewards\PostbackReceiver;
use App\Support\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * ASP の成果通知を受ける。GF Rewards（GET クエリ、または POST の JSON。2026-12-04 提携終了）・AD.TRACK（adTrack）・afb（afb）。
 *
 * GF Rewards:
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

    /**
     * AD.TRACK のキックバック（成果通知）を受ける（GET クエリ。機能仕様 6.6）。
     *
     * 通知の種類は URL の末尾（auto / pending / approved / rejected）。応答の本文は使われないので OK だけ。
     * 200 = 受け付けた（重複・会員不明・保留も含む）、400 = 必須項目の欠け・形式不正、500 = 処理の失敗（1分おきに最大10回やり直される）。
     * パス・送信元 IP の違いは VerifyPostbackSource が 404 を返す。
     */
    public function adTrack(Request $request, KickbackReceiver $receiver): Response
    {
        $params = array_map(fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v), $request->query());
        // 受け取った時刻はこちらで足す値なので、クエリで送られてきても使わない
        unset($params[KickbackHandler::RECEIVED_AT_PARAM]);
        $params[KickbackHandler::KIND_PARAM] = (string) $request->route('kind');

        $log = new PostbackLog([
            'provider' => KickbackHandler::PROVIDER,
            'method' => $request->method(),
            'ip_address' => ClientIp::forLog($request),
        ]);

        $outcome = $receiver->receive($log, $params);

        return self::plainResponse($outcome);
    }

    /**
     * afb のリアルタイムポストバック（成果通知）を受ける（GET クエリ。機能仕様 6.7）。
     *
     * 通知の種類は judge（0 未承認／1 承認／9 非承認）。
     * 200 = 受け付けた（重複・会員不明・保留も含む）、400 = 必須項目の欠け・形式不正、500 = 処理の失敗（再送を申し込んでいれば翌日から午前2時に最大3回）。
     * パス・送信元 IP の違いは VerifyPostbackSource が 404 を返す。
     */
    public function afb(Request $request, AfbPostbackReceiver $receiver): Response
    {
        $params = array_map(fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v), $request->query());
        // 受け取った時刻はこちらで足す値なので、クエリで送られてきても使わない
        unset($params[AfbPostbackReceiver::RECEIVED_AT_PARAM]);

        $log = new PostbackLog([
            'provider' => AfbPostbackHandler::PROVIDER,
            'method' => $request->method(),
            'ip_address' => ClientIp::forLog($request),
        ]);

        return self::plainResponse($receiver->receive($log, $params));
    }

    private static function plainResponse(?array $outcome): Response
    {
        [$body, $status] = match (true) {
            $outcome === null => ['error', 500],
            $outcome['result'] === 'invalid_params' => ['bad request', 400],
            default => ['OK', 200],
        };

        return response($body, $status)->header('Content-Type', 'text/plain');
    }
}
