<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignCategoryMapping;

/**
 * 案件一覧 API から取り込む ASP のカテゴリ名を、ポイフォのカテゴリにつなぐ（機能仕様 4.7）。
 * 取り込み1回ごとに作り、同じ名前は覚えておく。
 */
class CategoryMappings
{
    /** @var array<string, ?int> "provider\0name" => category_id */
    private array $resolved = [];

    /**
     * ASP のカテゴリ名に対応するポイフォのカテゴリID。対応表にない名前は「未対応」で足し、null（未分類）を返す。
     */
    public function categoryIdFor(string $provider, ?string $externalName): ?int
    {
        $name = trim((string) $externalName);
        if ($name === '') {
            return null;
        }
        $name = mb_substr($name, 0, 64);
        $key = $provider."\0".$name;
        if (! array_key_exists($key, $this->resolved)) {
            $mapping = CampaignCategoryMapping::firstOrCreate(['provider' => $provider, 'external_name' => $name]);
            $this->resolved[$key] = $mapping->campaign_category_id;
        }

        return $this->resolved[$key];
    }

    /** 対応先を変えた対応について、その ASP のその名前の案件のカテゴリを付け直す。付け直した件数を返す */
    public static function apply(CampaignCategoryMapping $mapping): int
    {
        return Campaign::query()
            ->where('provider', $mapping->provider)
            ->where('category', $mapping->external_name)
            ->where(fn ($q) => $mapping->campaign_category_id === null
                ? $q->whereNotNull('category_id')
                : $q->whereNull('category_id')->orWhere('category_id', '!=', $mapping->campaign_category_id))
            ->update(['category_id' => $mapping->campaign_category_id]);
    }
}
