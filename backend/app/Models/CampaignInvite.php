<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 招待URL限定の案件の招待URL（機能仕様 4.11）。発行・停止は CampaignInvites だけで行う */
class CampaignInvite extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime'];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by')->withTrashed();
    }

    /** 止めていない招待URL */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    /** 会員に渡す URL。案件詳細（静的ページ）に ?invite= を付けた形 */
    public function url(): string
    {
        return config('poifo.front_url').self::detailPath($this->campaign_id, $this->token);
    }

    /** 案件詳細のパス（招待URLから来たときは ?invite= を引き継ぐ） */
    public static function detailPath(int $campaignId, ?string $token): string
    {
        return '/campaigns/detail/?'.http_build_query(['id' => $campaignId] + ($token !== null ? ['invite' => $token] : []));
    }
}
