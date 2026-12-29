<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\PointTransaction;
use App\Models\User;
use App\Services\Members\MemberNoticeService;

/**
 * サイト内で達成が分かる自社案件のポイント（機能仕様 4.10）。
 *
 * 付けるのは、達成した時点でその案件が掲載中のときだけ。掲載をやめれば付かなくなる（案件の掲載が切り替えスイッチ）。
 */
class OwnCampaignRewards
{
    /** メールアドレスをはじめて確認した */
    public const EMAIL_VERIFICATION = 'email_verification';

    /** 管理画面・CSV に出す名前 */
    public const TRIGGERS = [self::EMAIL_VERIFICATION => 'メールアドレスの確認'];

    public function __construct(private MemberNoticeService $notices) {}

    /**
     * メールアドレスをはじめて確認した会員にポイントを付ける。掲載中の案件がなければ何もしない（null）。
     *
     * 呼び出し側で「はじめての確認か」を確かめ、会員の行をロックしたトランザクションの中で呼ぶこと。
     */
    public function emailVerified(User $user): ?PointTransaction
    {
        $campaign = Campaign::listed()->where('provider', 'own')->where('auto_reward', self::EMAIL_VERIFICATION)
            ->where('max_points', '>', 0)->orderBy('sort_order')->orderByDesc('id')->first();
        $key = self::EMAIL_VERIFICATION.':'.$user->id;

        if ($campaign === null || PointTransaction::where('reward_key', $key)->exists()) {
            return null;
        }

        $transaction = PointTransaction::create([
            'user_id' => $user->id,
            'type' => PointTransaction::TYPE_OWN_CAMPAIGN,
            'status' => PointTransaction::STATUS_CONFIRMED,
            'points' => $campaign->max_points,
            'description' => mb_substr($campaign->name, 0, 255),
            'reward_key' => $key,
            'confirmed_at' => now(),
        ]);
        $this->notices->ownCampaignRewarded($transaction);

        return $transaction;
    }

    /** もう達成していて、この案件ではポイントが付かない会員か */
    public static function isCompleted(Campaign $campaign, ?User $user): bool
    {
        return $campaign->auto_reward === self::EMAIL_VERIFICATION && $user !== null && $user->hasVerifiedEmail();
    }
}
