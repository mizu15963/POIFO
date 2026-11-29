<?php

namespace Tests\Feature;

use App\Models\Campaign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// 「最大」を付けるか（points_is_max）。成果地点が2つ以上・定率を含む案件だけ付ける（景品表示法の有利誤認を避ける。2026-11-29 yamada さん）
class CampaignPointsIsMaxTest extends TestCase
{
    use RefreshDatabase;

    private function campaign(string $id, array $actions, ?int $max): Campaign
    {
        return Campaign::create([
            'external_id' => $id, 'name' => "案件{$id}", 'click_url' => 'https://example.com/c', 'external_status' => 'started',
            'conversion_actions' => $actions, 'max_points' => $max,
        ]);
    }

    public function test_points_is_max_only_for_multiple_or_rate_actions(): void
    {
        $fixed = ['name' => 'インストール', 'incentive' => ['amount' => 50]];
        $rate = ['name' => '購入', 'incentive' => ['rate' => 1.5]];

        $single = $this->campaign('s', [$fixed], 50);
        $multi = $this->campaign('m', [$fixed, ['name' => 'レベル10', 'incentive' => ['amount' => 1200]]], 1200);
        $rateOnly = $this->campaign('r', [$rate], null);
        $mixed = $this->campaign('x', [$fixed, $rate], 50);

        $rows = collect($this->asApiHost()->getJson('/v1/campaigns?per_page=50')->assertOk()->json('data'))->keyBy('id');
        $this->assertFalse($rows[$single->id]['points_is_max']);
        $this->assertTrue($rows[$multi->id]['points_is_max']);
        $this->assertTrue($rows[$rateOnly->id]['points_is_max']);
        $this->assertTrue($rows[$mixed->id]['points_is_max']);

        $this->asApiHost()->getJson("/v1/campaigns/{$single->id}")->assertOk()->assertJsonPath('data.points_is_max', false);
        $this->asApiHost()->getJson("/v1/campaigns/{$multi->id}")->assertOk()->assertJsonPath('data.points_is_max', true);
    }
}
