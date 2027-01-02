<?php

namespace App\Models;

use App\Services\Campaigns\OwnCampaignRewards;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 案件。GF Rewards の案件は案件連携 API のキャッシュ、AD.TRACK・自社の案件は管理画面で登録したもの（ManualCampaigns、機能仕様 4.9）。
 * is_hidden / is_invite_only / is_featured / sort_order と特集の印（tags）は運営側の設定で、取り込み・登録・CSV では上書きしない。
 */
class Campaign extends Model
{
    /**
     * 特集の印（トップの案件メニュー、機能仕様 4.3）。キーは API の ?tag= と campaign_tags.tag の値。
     * 「おすすめ」は is_featured、「高還元」はポイント順なので、ここには入れない。
     */
    public const TAGS = [
        'beginner' => 'はじめて向け',
        'game' => 'ゲーム案件特集',
        'together' => 'みんなで挑戦中',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'user_platforms' => 'array',
            'conversion_actions' => 'array',
            'raw' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'synced_at' => 'datetime',
            'is_hidden' => 'boolean',
            'is_invite_only' => 'boolean',
            'is_featured' => 'boolean',
            'referral_excluded' => 'boolean',
            'reward_amount' => 'decimal:2',
            'reward_rate' => 'decimal:2',
            'incentive_rate' => 'decimal:2',
        ];
    }

    /** サイトに掲載している案件（一覧に出す）。招待URL限定の案件は含まない */
    public function scopeListed(Builder $query): Builder
    {
        return $query->available()->where('is_invite_only', false);
    }

    /**
     * 詳細を見て進んでよい案件。招待URL限定の案件は、その案件の止めていない招待URLのトークンがあるときだけ（機能仕様 4.11）。
     * 1件を開くところ（詳細・/go/）だけで使い、一覧には使わない。
     */
    public function scopeViewable(Builder $query, ?string $inviteToken): Builder
    {
        return $query->available()->where(fn (Builder $q) => $q->where('is_invite_only', false)
            ->when($inviteToken !== null, fn (Builder $q) => $q->orWhereHas('invites', fn (Builder $i) => $i->active()->where('token', $inviteToken))));
    }

    /** 配信中・非表示でない・期間内の案件。招待URL限定の案件も含むので、会員に見せる一覧には listed() を使う */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('external_status', 'started')
            ->where('is_hidden', false)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /** もう達成していてポイントが付かない案件を除く（メールアドレスを確認済みの会員には、メール登録の案件を出さない。機能仕様 4.10） */
    public function scopeNotCompletedBy(Builder $query, ?User $user): Builder
    {
        return $user?->hasVerifiedEmail()
            ? $query->where(fn (Builder $q) => $q->whereNull('auto_reward')->orWhere('auto_reward', '!=', OwnCampaignRewards::EMAIL_VERIFICATION))
            : $query;
    }

    /** ポイフォのカテゴリ（機能仕様 4.7）。category 列は ASP が付けたカテゴリ名なので名前を分けている */
    public function campaignCategory(): BelongsTo
    {
        return $this->belongsTo(CampaignCategory::class, 'category_id');
    }

    public function tags(): HasMany
    {
        return $this->hasMany(CampaignTag::class);
    }

    /** 特集の印が付いた案件だけ */
    public function scopeTagged(Builder $query, string $tag): Builder
    {
        return $query->whereHas('tags', fn (Builder $q) => $q->where('tag', $tag));
    }

    /**
     * 特集の印を付け直す（渡したものだけにする）。
     *
     * @param  list<string>  $tags  Campaign::TAGS のキー
     */
    public function syncTags(array $tags): void
    {
        $tags = array_values(array_intersect(array_keys(self::TAGS), $tags));
        $this->tags()->whereNotIn('tag', $tags)->delete();
        $have = $this->tags()->pluck('tag')->all();
        foreach (array_diff($tags, $have) as $tag) {
            $this->tags()->create(['tag' => $tag]);
        }
        $this->unsetRelation('tags');
    }

    /** @return list<string> 付いている特集の印（TAGS の順） */
    public function tagKeys(): array
    {
        $have = $this->tags->pluck('tag')->all();

        return array_values(array_filter(array_keys(self::TAGS), fn ($k) => in_array($k, $have, true)));
    }

    /** 招待URL（招待URL限定の案件。機能仕様 4.11） */
    public function invites(): HasMany
    {
        return $this->hasMany(CampaignInvite::class);
    }

    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }
}
