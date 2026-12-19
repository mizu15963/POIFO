<?php

namespace App\Services\GfRewards;

use App\Models\Conversion;
use App\Models\PostbackLog;
use App\Services\Alerts\AdminAlerter;
use App\Services\Conversions\PostbackAlerts;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 成果通知を1件処理して受信ログに残し、必要なら管理者に知らせる。
 * ASP からの受信（PostbackController）と、管理画面からの再処理（Admin\PostbackController）で同じ流れを通す。
 */
class PostbackReceiver
{
    public function __construct(private PostbackHandler $handler, private AdminAlerter $alerter, private PostbackAlerts $alerts) {}

    /**
     * hash を確かめてから処理する。結果は $log に書いて保存する（例外のときは result=error）。
     *
     * @return array{result: string, response: int, hold_reason?: string}|null 処理中に例外が起きたときは null
     */
    public function receive(PostbackLog $log, array $params): ?array
    {
        $log->fill([
            'params' => $params,
            'cv_id' => isset($params['cv_id']) ? substr((string) $params['cv_id'], 0, 128) : null,
        ]);

        try {
            if (! $this->handler->verifyHash($params)) {
                $outcome = ['result' => 'invalid_hash', 'response' => PostbackHandler::RESPONSE_NOT_GRANTED];
            } else {
                $log->hash_valid = true;
                $outcome = $this->handler->handle($params);
            }
        } catch (Throwable $e) {
            Log::error('Postback failed', ['cv_id' => $log->cv_id, 'exception' => $e]);
            $log->fill(['result' => 'error', 'error' => substr($e->getMessage(), 0, 2000)])->save();
            $this->alerter->notify('postback.error', '成果通知の処理に失敗しました', ['cv_id' => $log->cv_id]);

            return null;
        }

        $log->fill(['result' => $outcome['result'], 'response_code' => $outcome['response']])->save();

        $this->alertIfNeeded($log, $outcome);

        return $outcome;
    }

    private function alertIfNeeded(PostbackLog $log, array $outcome): void
    {
        if ($outcome['result'] === 'invalid_hash') {
            $this->alerter->notify('postback.invalid_hash', '署名（hash）が一致しない成果通知が届きました', ['cv_id' => $log->cv_id, '送信元IP' => $log->ip_address]);
        }

        $this->alerts->afterReceive($log, $outcome, ['入口' => Conversion::ENTRIES[PostbackHandler::entryOf($log->params ?? [])] ?? '']);
    }
}
