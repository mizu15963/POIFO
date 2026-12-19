<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 案件一覧 API から取り込む ASP のカテゴリ名 → ポイフォのカテゴリの対応（機能仕様 4.7）。
 * campaign_category_id が null の行は「未対応」（取り込みで知らない名前が来たときに自動で足す）。
 */
class CampaignCategoryMapping extends Model
{
    protected $guarded = ['id'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(CampaignCategory::class, 'campaign_category_id');
    }
}
