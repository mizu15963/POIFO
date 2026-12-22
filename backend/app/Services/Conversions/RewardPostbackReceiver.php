<?php

namespace App\Services\Conversions;

use App\Models\PostbackLog;
use App\Services\Alerts\AdminAlerter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 署名のない ASP（AD.TRACK・afb）の成果通知を1件処理して受信ログに残し、必要なら管理者に知らせる。
 * 受信（PostbackController）と、管理画面からの「処理失敗」の再処理で同じ流れを通す。
 */
abstract class RewardPostbackReceiver
{
    /** 受け取った時刻。通知に日時がないときの成果日時に使う。クエリで届いた値は PostbackController が捨てる */
    public const RECEIVED_AT_PARAM = '_received_at';

    public function __construct(private AdminAlerter $alerter, private PostbackAlerts $alerts) {}

    /** campaigns.provider・postback_logs.provider の値 */
    abstract protected function provider(): string;

    /** 成果の ID が入っているパラメータの名前 */
    abstract protected function cvIdParam(): string;

    /** @return array{result: string, hold_reason?: string, errors?: list<string>} */
    abstract protected function handle(array $params): array;

    /**
     * 受け取った時刻を _received_at として足して残す。結果は $log に書いて保存する（例外のときは result=error）。
     *
     * @return array{result: string, hold_reason?: string, errors?: list<string>}|null 処理中に例外が起きたときは null
     */
    public function receive(PostbackLog $log, array $params): ?array
    {
        // 再処理では最初に受け取った時刻のまま
        $params[self::RECEIVED_AT_PARAM] ??= now()->toIso8601String();

        $cvId = $params[$this->cvIdParam()] ?? null;
        $log->fill([
            'provider' => $this->provider(),
            'params' => $params,
            'cv_id' => is_scalar($cvId) ? substr((string) $cvId, 0, 128) : null,
        ]);

        try {
            $outcome = $this->handle($params);
        } catch (Throwable $e) {
            Log::error('Postback failed', ['provider' => $this->provider(), 'cv_id' => $log->cv_id, 'exception' => $e]);
            $log->fill(['result' => 'error', 'error' => substr($e->getMessage(), 0, 2000)])->save();
            $this->alerter->notify('postback.error', '成果通知の処理に失敗しました', ['ASP' => $this->provider(), 'cv_id' => $log->cv_id]);

            return null;
        }

        $log->fill([
            'result' => $outcome['result'],
            'error' => isset($outcome['errors']) ? '足りない・読めない項目: '.implode(', ', $outcome['errors']) : null,
        ])->save();

        if ($outcome['result'] === 'invalid_params') {
            // ASP 側の設定ミスの可能性が高いので知らせる（400 を返すので、先方でも気付ける）
            $this->alerter->notify('postback.invalid_params', '必須項目が欠けた・形式が違う成果通知が届きました（400 を返しました）', [
                'ASP' => $this->provider(), 'cv_id' => $log->cv_id, '項目' => implode(', ', $outcome['errors'] ?? []),
            ]);
        }

        $this->alerts->afterReceive($log, $outcome);

        return $outcome;
    }
}
