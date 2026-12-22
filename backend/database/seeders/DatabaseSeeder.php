<?php

namespace Database\Seeders;

use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\Event;
use App\Models\PointTransaction;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\Exchange\ExchangeMethod;
use Illuminate\Database\Seeder;

/**
 * ローカル開発用のサンプルデータ（php artisan db:seed）。本番では実行しない。
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command->error('本番ではサンプルデータを入れません。');

            return;
        }

        foreach ([['サンプル アプリインストール', 'アプリインストール', 300, true], ['サンプル 無料会員登録', '無料会員登録', 500, true], ['サンプル クレジットカード発行', 'クレジットカード（申込・発券）', 8000, false]] as $i => [$name, $category, $points, $featured]) {
            Campaign::updateOrCreate(['provider' => 'sample', 'external_id' => 'sample-'.$i], [
                'name' => $name,
                'category_id' => CampaignCategory::firstOrCreate(['name' => $category])->id,
                'click_url' => 'https://example.com/click/sample-'.$i,
                'external_status' => 'started',
                'max_points' => $points,
                'is_featured' => $featured,
                'description' => 'ローカル開発用のサンプル案件です。',
                'conversion_condition' => '新規の方のみ対象。',
                'conversion_actions' => [['name' => $category, 'incentive' => ['amount' => $points], 'approve_conversion_limit_days' => 30]],
            ]);
        }

        Event::updateOrCreate(['title' => 'みんなでゲーム案件に挑戦（サンプル）'], [
            'summary' => 'Zoom でみんなで進めるオンラインイベントのサンプルです。',
            'starts_at' => now()->addDays(7)->setTime(20, 0),
            'ends_at' => now()->addDays(7)->setTime(21, 0),
            'format' => 'オンライン（Zoom）',
            'join_url' => 'https://zoom.us/j/0000000000',
            'capacity' => 20,
            'reward_points' => 100,
            'status' => Event::STATUS_PUBLISHED,
        ]);

        // 換金申請の確認画面用のサンプル会員（ポイントあり・デジタルギフト®に申請済み）
        foreach ([0, 1] as $i) {
            $user = User::firstOrCreate(['line_user_id' => 'Usample'.$i], ['display_name' => 'サンプル会員'.($i + 1), 'status' => User::STATUS_ACTIVE]);

            if ($user->wasRecentlyCreated) {
                PointTransaction::create(['user_id' => $user->id, 'type' => 'adjustment', 'status' => 'confirmed', 'points' => 5000, 'description' => 'サンプル付与']);
                $request = WithdrawalRequest::create([
                    'user_id' => $user->id, 'exchange_method' => ExchangeMethod::DIGITAL_GIFT, 'points' => 3000, 'yen_per_point' => 1,
                    'amount_yen' => 3000, 'fee_yen' => 0, 'status' => WithdrawalRequest::STATUS_REQUESTED, 'recipient_snapshot' => [],
                    'reviewable_after' => now(),
                ]);
                PointTransaction::create([
                    'user_id' => $user->id, 'type' => PointTransaction::TYPE_WITHDRAWAL, 'status' => PointTransaction::STATUS_CONFIRMED,
                    'points' => -3000, 'description' => 'ポイント交換（デジタルギフト®）', 'withdrawal_request_id' => $request->id, 'confirmed_at' => now(),
                ]);
            }
        }
    }
}
