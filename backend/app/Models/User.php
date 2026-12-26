<?php

namespace App\Models;

use App\Services\Points\PointExpiry;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * 会員。ログインは LINE のみ。退会しても行は消さない（再入会での不正防止）。
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUlids;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_LABELS = [
        self::STATUS_ACTIVE => '有効',
        self::STATUS_SUSPENDED => '停止中',
        self::STATUS_WITHDRAWN => '退会済み',
    ];

    protected $fillable = ['line_user_id', 'display_name', 'avatar_url', 'status', 'last_login_at'];

    protected $hidden = ['line_user_id', 'remember_token', 'email'];

    /** HasUlids で自動採番する列（主キーは通常の連番のまま） */
    public function uniqueIds(): array
    {
        return ['uid'];
    }

    protected function casts(): array
    {
        return [
            'last_login_at' => 'datetime',
            'last_active_on' => 'date',
            'news_seen_at' => 'datetime',
            'suspended_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'referral_disabled_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'email_marketing_opt_in' => 'boolean',
            'email_conversion_notice' => 'boolean',
            'terms_agreed_at' => 'datetime',
            'last_point_earned_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * メールアドレスを入れたか（確認待ちを含む。機能仕様 3.5）。
     * 入れていない会員は案件に進めず、初回登録（S27）へ案内する。確認待ちなら案件には進める。
     */
    public function hasRegisteredEmail(): bool
    {
        return $this->email !== null || $this->emailVerifications()->exists();
    }

    /** いまの版の利用規約・プライバシーポリシーに同意しているか（機能仕様 3.5。版を上げたら同意を取り直す） */
    public function hasAgreedCurrentTerms(): bool
    {
        return $this->terms_agreed_at !== null && $this->terms_version === (string) config('poifo.terms_version');
    }

    /**
     * 初回登録（S27）に案内する会員か。メールアドレスが未登録か、いまの版の規約に同意していない。
     * この会員は案件に進めない（/go/{id} で S27 へ移す）
     */
    public function needsWelcome(): bool
    {
        return ! $this->hasRegisteredEmail() || ! $this->hasAgreedCurrentTerms();
    }

    /**
     * ポイントの有効期限の日（機能仕様 5.3。最後に確定ポイントを獲得した日から180日）。
     * この日の終わりまで使え、次の日の失効処理で失効する。獲得したことがなければ null
     */
    public function pointsExpireOn(): ?CarbonInterface
    {
        return $this->last_point_earned_at?->copy()->startOfDay()->addDays(PointExpiry::VALID_DAYS);
    }

    /** メールアドレスを確認済みか（換金の申請に必要） */
    public function hasVerifiedEmail(): bool
    {
        return $this->email !== null && $this->email_verified_at !== null;
    }

    public function emailVerifications(): HasMany
    {
        return $this->hasMany(EmailVerification::class);
    }

    /** 確認中のアドレス（なければ null） */
    public function pendingEmailVerification(): ?EmailVerification
    {
        return $this->emailVerifications()->latest('id')->first();
    }

    public function pointTransactions(): HasMany
    {
        return $this->hasMany(PointTransaction::class);
    }

    public function withdrawalRequests(): HasMany
    {
        return $this->hasMany(WithdrawalRequest::class);
    }

    public function conversions(): HasMany
    {
        return $this->hasMany(Conversion::class);
    }

    public function eventParticipations(): HasMany
    {
        return $this->hasMany(EventParticipant::class);
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    /** お知らせの未読の数（最後にお知らせ一覧を開いた日時より後に公開されたもの。開いたことがなければ登録日時から） */
    public function unreadNewsCount(): int
    {
        $since = $this->news_seen_at ?? $this->created_at;

        return News::visible()->when($since, fn ($q) => $q->where('published_at', '>', $since))->count();
    }

    /** 自分宛ての個別のお知らせの未読の数（機能仕様 11.1.1） */
    public function unreadNoticeCount(): int
    {
        return $this->notices()->whereNull('read_at')->count();
    }

    public function notices(): HasMany
    {
        return $this->hasMany(MemberNotice::class);
    }

    /** 紹介元（登録のときだけ入れ、あとで変えない） */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referred_by_user_id');
    }

    /** 紹介した友達 */
    public function referees(): HasMany
    {
        return $this->hasMany(self::class, 'referred_by_user_id');
    }
}
