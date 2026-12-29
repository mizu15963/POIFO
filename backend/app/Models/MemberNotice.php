<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 会員1人に宛てた個別のお知らせ（機能仕様 11.1.1）。作るのは MemberNoticeService だけ。
 * 本文は全員向けのお知らせ（News）と同じくプレーンテキスト。
 */
class MemberNotice extends Model
{
    /** 管理画面から手で送ったもの */
    public const KIND_MESSAGE = 'message';

    public const KIND_POINTS_ADJUSTED = 'points_adjusted';

    public const KIND_CONVERSION = 'conversion';

    public const KIND_REFERRAL_REWARD = 'referral_reward';

    public const KIND_RANK_UP = 'rank_up';

    public const KIND_EVENT_REWARD = 'event_reward';

    public const KIND_CAMPAIGN_REWARD = 'campaign_reward';

    public const KIND_POINTS_EXPIRED = 'points_expired';

    public const KIND_GIFT_ISSUED = 'gift_issued';

    public const KIND_WITHDRAWAL_REJECTED = 'withdrawal_rejected';

    /** 管理画面に出す種類の名前。フロントは kind で行き先のリンクを決めるので、値は変えない */
    public const KIND_LABELS = [
        self::KIND_MESSAGE => '運営からの連絡',
        self::KIND_POINTS_ADJUSTED => 'ポイント調整',
        self::KIND_CONVERSION => '案件の成果',
        self::KIND_REFERRAL_REWARD => '紹介報酬',
        self::KIND_RANK_UP => '紹介ランク',
        self::KIND_EVENT_REWARD => 'イベント参加',
        self::KIND_CAMPAIGN_REWARD => '自社案件の達成',
        self::KIND_POINTS_EXPIRED => 'ポイント失効',
        self::KIND_GIFT_ISSUED => 'ギフト発行',
        self::KIND_WITHDRAWAL_REJECTED => 'ポイント返却',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by')->withTrashed();
    }
}
