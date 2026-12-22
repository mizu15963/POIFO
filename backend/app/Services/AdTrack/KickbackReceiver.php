<?php

namespace App\Services\AdTrack;

use App\Models\PostbackLog;
use App\Services\Alerts\AdminAlerter;
use App\Services\Conversions\PostbackAlerts;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * AD.TRACK のキックバックを1件処理して受信ログに残し、必要なら管理者に知らせる。
 * 受信（PostbackController::adTrack）と、管理画面からの「処理失敗」の再処理で同じ流れを通す。
 */
class KickbackReceiver
{
    public function __construct(private KickbackHandler $handler, private AdminAlerter $alerter, private PostbackAlerts $alerts) {}

    /**
     * $params には URL の末尾を _kind として入れておく。受け取った時刻を _received_at として足して残す。結果は $log に書いて保存する（例外のときは result=error）。
     *
     * @return array{result: string, hold_reason?: string, errors?: list<string>}|null 処理中に例外が起きたときは null
     */
    public function receive(PostbackLog $log, array $params): ?array
    {
        // 受け取った時刻。日時（date など）が付いていない通知の成果日時に使う。再処理では最初に受け取った時刻のまま
        $params[KickbackHandler::RECEIVED_AT_PARAM] ??= now()->toIso8601String();

        $log->fill([
            'provider' => KickbackHandler::PROVIDER,
            'params' => $params,
            'cv_id' => isset($params['cv_id']) && is_scalar($params['cv_id']) ? substr((string) $params['cv_id'], 0, 128) : null,
        ]);

        try {
            $outcome = $this->handler->handle($params);
        } catch (Throwable $e) {
            Log::error('AD.TRACK kickback failed', ['cv_id' => $log->cv_id, 'exception' => $e]);
            $log->fill(['result' => 'error', 'error' => substr($e->getMessage(), 0, 2000)])->save();
            $this->alerter->notify('postback.error', '成果通知の処理に失敗しました', ['ASP' => KickbackHandler::PROVIDER, 'cv_id' => $log->cv_id]);

            return null;
        }

        $log->fill([
            'result' => $outcome['result'],
            'error' => isset($outcome['errors']) ? '足りない・読めない項目: '.implode(', ', $outcome['errors']) : null,
        ])->save();

        if ($outcome['result'] === 'invalid_params') {
            // セレス側の設定ミスの可能性が高いので知らせる（400 を返すので、先方でも気付ける）
            $this->alerter->notify('postback.invalid_params', '必須項目が欠けた・形式が違う成果通知が届きました（400 を返しました）', [
                'ASP' => KickbackHandler::PROVIDER, 'cv_id' => $log->cv_id, '項目' => implode(', ', $outcome['errors'] ?? []),
            ]);
        }

        $this->alerts->afterReceive($log, $outcome);

        return $outcome;
    }
}
