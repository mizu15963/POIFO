<?php

namespace App\Services\Conversions;

use App\Models\Conversion;
use App\Models\PostbackLog;
use App\Services\Alerts\AdminAlerter;

/**
 * 成果通知を処理したあとの管理者メール（保留・確定後の状態の食い違い・短時間の大量受信）。ASP 共通。
 * 送信はキューで、同じ種類は AdminAlerter がまとめる。
 */
class PostbackAlerts
{
    public function __construct(private AdminAlerter $alerter) {}

    /** @param  array<string, string>  $holdDetails  保留のメールに足す項目（入口など） */
    public function afterReceive(PostbackLog $log, array $outcome, array $holdDetails = []): void
    {
        $details = ['ASP' => (string) $log->provider, 'cv_id' => $log->cv_id, '送信元IP' => $log->ip_address];

        if (isset($outcome['hold_reason'])) {
            $reason = Conversion::HOLD_REASONS[$outcome['hold_reason']] ?? $outcome['hold_reason'];
            $this->alerter->notify('postback.held.'.$outcome['hold_reason'], '成果通知を保留にしました（'.$reason.'）', $details + $holdDetails);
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
