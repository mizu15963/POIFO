<?php

namespace App\Services\GfRewards;

use App\Models\Conversion;
use App\Models\PostbackLog;
use App\Services\Alerts\AdminAlerter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 成果通知を1件処理して受信ログに残し、必要なら管理者に知らせる。
 * ASP からの受信（PostbackController）と、管理画面からの再処理（Admin\PostbackController）で同じ流れを通す。
 */
class PostbackReceiver
{
    public function __construct(private PostbackHandler $handler, private AdminAlerter $alerter) {}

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
        $details = ['cv_id' => $log->cv_id, '送信元IP' => $log->ip_address];

        if ($outcome['result'] === 'invalid_hash') {
            $this->alerter->notify('postback.invalid_hash', '署名（hash）が一致しない成果通知が届きました', $details);
        }

        if (isset($outcome['hold_reason'])) {
            $reason = Conversion::HOLD_REASONS[$outcome['hold_reason']] ?? $outcome['hold_reason'];
            $details['入口'] = Conversion::ENTRIES[PostbackHandler::entryOf($log->params ?? [])] ?? '';
            $this->alerter->notify('postback.held.'.$outcome['hold_reason'], '成果通知を保留にしました（'.$reason.'）', $details);
        }

        if ($outcome['result'] === 'status_conflict') {
            // 台帳は変えていない。ASP 側で取り消し・承認し直しがあった可能性があるので、管理者が確かめる
            $this->alerter->notify('postback.status_conflict', '確定済みの成果に、違う状態の通知が届きました（台帳は変えていません）', $details + [
                '確定済みの状態' => Conversion::STATUS_LABELS[$outcome['current_status']] ?? '',
                '届いた状態' => Conversion::STATUS_LABELS[$outcome['conflict_status']] ?? '',
            ]);
        }

        $limit = (int) config('poifo.postback.burst_per_minute');
        if ($limit > 0 && PostbackLog::where('created_at', '>=', now()->subMinute())->count() > $limit) {
            $this->alerter->notify('postback.burst', '成果通知が短時間に大量に届いています', ['直近1分の件数の上限' => $limit]);
        }
    }
}
