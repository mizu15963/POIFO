<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * イベントの参加（イベントと会員の組で1行）。参加したかどうかはこの表で判定する。
 * 状態は EventParticipationService だけで変える。
 * ミーティングにはニックネームで入ってよいので、参加認証コード（attendance_code）をチャットに送ってもらって会員と紐付ける。
 */
class EventParticipant extends Model
{
    public const STATUS_JOINED = 'joined';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_ATTENDED = 'attended';

    public const STATUS_ABSENT = 'absent';

    /** 上限人数に数える状態（取り消し以外） */
    public const COUNTED_STATUSES = [self::STATUS_JOINED, self::STATUS_ATTENDED, self::STATUS_ABSENT];

    public const STATUS_LABELS = [
        self::STATUS_JOINED => '参加予定',
        self::STATUS_CANCELLED => '取り消し',
        self::STATUS_ATTENDED => '参加済み',
        self::STATUS_ABSENT => '不参加',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime', 'cancelled_at' => 'datetime', 'checked_at' => 'datetime',
            'start_checked_at' => 'datetime', 'end_checked_at' => 'datetime',
        ];
    }

    /** 開始時の確認の種類（管理画面でコードを入れて付ける。docs/specs/functional-spec.md 8.2） */
    public const PRESENCE_START = 'start';

    public const PRESENCE_END = 'end';

    public const PRESENCE_LABELS = [self::PRESENCE_START => '開始時', self::PRESENCE_END => '終了時'];

    public static function presenceColumn(string $point): string
    {
        return $point === self::PRESENCE_START ? 'start_checked_at' : 'end_checked_at';
    }

    /** 開始時・終了時の確認がそろっている（参加済みにできる） */
    public function isPresenceConfirmed(): bool
    {
        return $this->start_checked_at !== null && $this->end_checked_at !== null;
    }

    protected static function booted(): void
    {
        // コードなしで作られても必ず振る（参加の受付は EventParticipationService で、そこではイベントの行をロックしてから作る）
        static::creating(function (self $participant) {
            $participant->attendance_code ??= self::newCode($participant->event_id);
        });
    }

    /** イベントの中で重ならない数字6桁の参加認証コード（乱数） */
    public static function newCode(int $eventId): string
    {
        do {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while (self::query()->where('event_id', $eventId)->where('attendance_code', $code)->exists());

        return $code;
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rewardTransaction(): HasOne
    {
        return $this->hasOne(PointTransaction::class);
    }

    public function isCounted(): bool
    {
        return in_array($this->status, self::COUNTED_STATUSES, true);
    }
}
