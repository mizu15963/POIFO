<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ポイフォのカテゴリ（機能仕様 4.7）。案件は campaigns.category_id でつながる。
 * label はメニューのボタンに出す短い表示名（空なら name）、sort_order は並び（空は掲載中の件数順）、in_menu はメニューに出すか。
 */
class CampaignCategory extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['in_menu' => 'boolean', 'sort_order' => 'integer'];
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class, 'category_id');
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(CampaignCategoryMapping::class);
    }

    /** メニューのボタンに出す名前 */
    public function displayLabel(): string
    {
        return $this->label ?: $this->name;
    }
}
