<?php

namespace App\Models;

use App\Services\Points\PointExpiry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ポイント台帳の1行。残高は status=confirmed の合計。
 */
class PointTransaction extends Model
{
    public const TYPE_CONVERSION = 'conversion';

    public const TYPE_ADJUSTMENT = 'adjustment';

    public const TYPE_WITHDRAWAL = 'withdrawal';

    public const TYPE_WITHDRAWAL_REFUND = 'withdrawal_refund';

    public const TYPE_EXPIRY = 'expiry';

    public const TYPE_EVENT_REWARD = 'event_reward';

    /** サイト内で達成が分かる自社案件（機能仕様 4.10） */
    public const TYPE_OWN_CAMPAIGN = 'own_campaign';

    /** 紹介した友達の案件の成果から付く紹介報酬（機能仕様 15.3） */
    public const TYPE_REFERRAL = 'referral';

    public const TYPE_REFERRAL_INITIAL = 'referral_initial';

    /** 会員・管理画面に出す種類の名前 */
    public const TYPE_LABELS = [
        self::TYPE_CONVERSION => '案件の成果',
        self::TYPE_ADJUSTMENT => '運営による調整',
        self::TYPE_WITHDRAWAL => '換金',
        self::TYPE_WITHDRAWAL_REFUND => '換金の取り消し（返却）',
        self::TYPE_EXPIRY => '失効',
        self::TYPE_EVENT_REWARD => 'イベント参加',
        self::TYPE_OWN_CAMPAIGN => '案件の達成',
        self::TYPE_REFERRAL => '紹介報酬',
        self::TYPE_REFERRAL_INITIAL => '紹介の初回特典',
    ];

    public const STATUS_LABELS = [
        'pending' => '判定中',
        'confirmed' => '確定',
        'rejected' => '否認',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_REJECTED = 'rejected';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // 確定したプラスの行で、ポイントの有効期限（最後に獲得した日＋180日）を延ばす（機能仕様 5.3）。
        // 付与・確定する場所（成果通知・イベント・紹介・調整）がどこでも漏れないよう、モデルのイベントで1か所にまとめる
        static::saved(fn (PointTransaction $t) => PointExpiry::recordEarned($t));
    }

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'points' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** 交換（換金）とその取り消しの行が、どの申請（＝どの交換先）のものか */
    public function withdrawalRequest(): BelongsTo
    {
        return $this->belongsTo(WithdrawalRequest::class);
    }

    public function conversion(): BelongsTo
    {
        return $this->belongsTo(Conversion::class);
    }
}
