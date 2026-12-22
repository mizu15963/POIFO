<?php

namespace App\Services\Conversions;

use App\Models\Campaign;
use App\Services\Campaigns\ManualCampaigns;

/**
 * 管理画面で登録した案件の報酬額と、通知の報酬額の突き合わせ（機能仕様 6.6・6.7）。AD.TRACK・afb で共通。
 */
class RewardCheck
{
    /**
     * @param  mixed  $price  通知の報酬額（ポイフォが受け取る額）
     * @param  mixed  $sales  通知の購入額（ない通知は null か空）
     * @param  int  $cap  1件の付与の上限（ポイント）。0 なら確かめない
     * @return array{0: ?string, 1: ?int} [保留の理由（問題なければ null）, 案件情報のポイント数（定額案件のみ）]
     */
    public static function check(Campaign $campaign, mixed $price, mixed $sales, int $points, int $cap): array
    {
        $price = ManualCampaigns::toHundredths($price) ?? 0;
        $expected = null;

        if ($campaign->revenue_type === 'fixed_rate') {
            // 定率: 報酬額が 購入額 × 登録した率 を超えないこと（購入額がない通知は確かめられない）
            $sales = ManualCampaigns::toHundredths($sales);
            $rate = ManualCampaigns::toHundredths($campaign->reward_rate) ?? 0; // 0.01% 単位
            if ($sales !== null && $price * 10000 > $sales * $rate) {
                return ['amount_over_limit', null];
            }
        } else {
            // 定額: 登録した報酬額と同じこと
            $expected = (int) $campaign->max_points;
            if ($price !== (ManualCampaigns::toHundredths($campaign->reward_amount) ?? -1)) {
                return ['amount_mismatch', $expected];
            }
        }

        if ($cap > 0 && $points > $cap) {
            return ['amount_over_cap', $expected];
        }

        return [null, $expected];
    }
}
