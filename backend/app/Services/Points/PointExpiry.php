<?php

namespace App\Services\Points;

use App\Models\AdminAuditLog;
use App\Models\PointTransaction;
use App\Models\User;
use App\Services\Members\MemberNoticeService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * ポイントの有効期限（機能仕様 5.3、利用規約11条）。
 *
 * - 期限は最後に確定ポイントを獲得した日から180日（users.last_point_earned_at）。新しく獲得するたびに全体が延びる
 * - 延びるのは EXTENDING_TYPES のプラスの行が確定したときだけ（判定中・換金の取り消しで戻ったポイントでは延びない）
 * - 期限が過ぎたら、利用可能ポイントを全部「失効」で台帳から引く（毎日1回 points:expire）
 * - 申請済みの換金は申請の時点で引いているので、失効の対象にならない
 */
class PointExpiry
{
    public const VALID_DAYS = 180;

    /** 確定したら期限が延びる種類 */
    public const EXTENDING_TYPES = [
        PointTransaction::TYPE_CONVERSION,
        PointTransaction::TYPE_EVENT_REWARD,
        PointTransaction::TYPE_OWN_CAMPAIGN,
        PointTransaction::TYPE_REFERRAL,
        PointTransaction::TYPE_REFERRAL_INITIAL,
        PointTransaction::TYPE_ADJUSTMENT,
    ];

    public function __construct(private PointBalance $balance, private MemberNoticeService $notices) {}

    /**
     * 台帳の行が確定したら、会員の最終獲得日時を進める（PointTransaction の saved イベントから呼ぶ）。
     * 古い日時で上書きしないよう、今より新しいときだけ書く
     */
    public static function recordEarned(PointTransaction $t): void
    {
        if ($t->status !== PointTransaction::STATUS_CONFIRMED || $t->points <= 0 || ! in_array($t->type, self::EXTENDING_TYPES, true)) {
            return;
        }
        if (! $t->wasRecentlyCreated && ! $t->wasChanged('status')) {
            return;
        }

        $at = $t->confirmed_at ?? now();
        User::query()
            ->whereKey($t->user_id)
            ->where(fn ($q) => $q->whereNull('last_point_earned_at')->orWhere('last_point_earned_at', '<', $at))
            ->update(['last_point_earned_at' => $at]);
    }

    /**
     * 期限が過ぎた会員の利用可能ポイントを失効させる。失効させた会員の数を返す。
     * 期限の日（最終獲得日＋180日）の終わりまでは使えるので、その次の日から失効させる
     */
    public function expireDue(?CarbonInterface $now = null): int
    {
        $now ??= now();
        // last_point_earned_at の日付 + 180日 < 今日 ⇔ last_point_earned_at < 今日0時 − 180日
        $threshold = $now->copy()->startOfDay()->subDays(self::VALID_DAYS);
        $count = 0;

        User::query()
            ->where('status', '!=', User::STATUS_WITHDRAWN)
            ->whereNotNull('last_point_earned_at')
            ->where('last_point_earned_at', '<', $threshold)
            ->select('id')
            ->chunkById(200, function ($users) use ($threshold, &$count) {
                foreach ($users as $row) {
                    if ($this->expireUser($row->id, $threshold)) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    private function expireUser(int $userId, CarbonInterface $threshold): bool
    {
        return DB::transaction(function () use ($userId, $threshold) {
            // 換金申請・ポイント調整と同時に動いても残高が狂わないよう、会員の行をロックしてから見直す
            $user = User::query()->lockForUpdate()->find($userId);
            if (! $user || $user->status === User::STATUS_WITHDRAWN
                || $user->last_point_earned_at === null || ! $user->last_point_earned_at->lessThan($threshold)) {
                return false;
            }

            $available = $this->balance->for($user)['available'];
            if ($available <= 0) {
                return false;
            }

            $expireOn = $user->pointsExpireOn();
            $transaction = PointTransaction::create([
                'user_id' => $user->id,
                'type' => PointTransaction::TYPE_EXPIRY,
                'status' => PointTransaction::STATUS_CONFIRMED,
                'points' => -$available,
                'description' => 'ポイントの有効期限切れ（'.$expireOn?->format('Y/m/d').'まで）',
                'confirmed_at' => now(),
            ]);

            $this->notices->pointsExpired($transaction);

            // 管理画面の操作ログでも分かるようにする（自動の処理なので管理者は空）
            AdminAuditLog::create([
                'admin_id' => null,
                'action' => 'points.expired',
                'target_type' => 'user',
                'target_id' => $user->id,
                'payload' => [
                    'points' => $available,
                    'last_point_earned_at' => $user->last_point_earned_at->toDateTimeString(),
                    'point_transaction_id' => $transaction->id,
                ],
            ]);

            return true;
        });
    }
}
