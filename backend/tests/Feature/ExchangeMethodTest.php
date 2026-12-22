<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\PointTransaction;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\Withdrawals\WithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\NoRecipientExchangeHandler;
use Tests\TestCase;

/**
 * 交換先を増やせる作り（docs/specs/functional-spec.md 7.5）。
 */
class ExchangeMethodTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // テストではデジタルギフト®の交換先は購入IDがないので出ない。交換先を足せる作りを、テスト用の交換先で確かめる
        $this->addGiftMethod();
    }

    /** テスト用の交換先を足す */
    private function addGiftMethod(array $overrides = []): void
    {
        config(['poifo.exchange_methods.gift' => array_merge([
            'name' => 'テスト用ギフト券',
            'short_name' => 'ギフト券',
            'description' => 'テスト用',
            'icon' => null,
            'status' => 'open',
            'sort' => 2,
            'min_points' => 500,
            'step_points' => 500,
            'max_points' => 3000,
            'yen_per_point' => 0.5,
            'fee' => ['type' => 'fixed', 'amount_yen' => 100],
            'review_days' => 0,
            'handler' => NoRecipientExchangeHandler::class,
        ], $overrides)]);
    }

    private function member(int $points = 5000): User
    {
        $user = User::factory()->create();
        PointTransaction::create(['user_id' => $user->id, 'type' => 'conversion', 'status' => 'confirmed', 'points' => $points]);

        return $user;
    }

    public function test_exchange_methods_are_sorted_and_hidden_ones_are_left_out(): void
    {
        config(['poifo.exchange_methods.second' => array_merge(config('poifo.exchange_methods.gift'), ['name' => '2つ目', 'sort' => 0, 'status' => 'suspended'])]);
        config(['poifo.exchange_methods.secret' => array_merge(config('poifo.exchange_methods.gift'), ['status' => 'hidden'])]);

        $this->asApiHost()->getJson('/v1/exchange-methods')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.code', 'second')
            ->assertJsonPath('data.0.accepting', false)
            ->assertJsonPath('data.1.code', 'gift')
            ->assertJsonPath('data.1.min_points', 500)
            ->assertJsonPath('data.1.requires_recipient', false)
            ->assertJsonMissingPath('data.1.payment_schedule_now');
    }

    public function test_method_uses_its_own_conditions_and_snapshots_rate_and_fee(): void
    {
        $user = $this->member(5000);

        // 刻み・上限はその交換先の条件で見る
        $this->actingAs($user)->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 700, 'method' => 'gift'])
            ->assertUnprocessable()->assertJsonValidationErrors(['points' => '500 ポイント単位で申請してください。']);
        $this->actingAs($user)->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 3500, 'method' => 'gift'])
            ->assertUnprocessable()->assertJsonValidationErrors(['points' => '1回に申請できるのは 3,000 ポイントまでです。']);

        // レート 0.5円・手数料 100円
        $this->actingAs($user)->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 1000, 'method' => 'gift'])
            ->assertCreated()
            ->assertJsonPath('data.exchange_method', 'gift')
            ->assertJsonPath('data.amount_yen', 400);

        $request = WithdrawalRequest::sole();
        $this->assertSame(500, $request->amount_yen);
        $this->assertSame(100, $request->fee_yen);
        $this->assertTrue($request->isReviewable());
        $this->assertDatabaseHas('point_transactions', ['withdrawal_request_id' => $request->id, 'points' => -1000, 'description' => 'ポイント交換（ギフト券）']);

        // あとで条件を変えても、出た申請には影響しない
        config(['poifo.exchange_methods.gift.yen_per_point' => 2]);
        $this->assertSame(500, $request->fresh()->amount_yen);
        $this->assertSame(0.5, $request->fresh()->yen_per_point);

        // ポイント履歴から交換先をたどれる
        $this->actingAs($user)->asApiHost()->getJson('/v1/me/points')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'withdrawal')
            ->assertJsonPath('data.0.exchange_method', 'gift')
            ->assertJsonPath('data.0.exchange_method_name', 'テスト用ギフト券')
            ->assertJsonPath('data.1.exchange_method', null);
    }

    public function test_suspended_hidden_or_unknown_method_cannot_be_requested(): void
    {
        config(['poifo.exchange_methods.gift.status' => 'suspended']);
        config(['poifo.exchange_methods.secret' => array_merge(config('poifo.exchange_methods.gift'), ['status' => 'hidden'])]);
        $user = $this->member(5000);

        $this->actingAs($user)->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 1000, 'method' => 'gift'])
            ->assertUnprocessable()->assertJsonValidationErrors(['method' => '「テスト用ギフト券」は現在受付を停止しています。']);

        foreach (['secret', 'bank_transfer'] as $method) {
            $this->actingAs($user)->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 1000, 'method' => $method])
                ->assertUnprocessable()->assertJsonValidationErrors(['method' => 'この交換先は選べません。']);
        }

        $this->assertSame(0, WithdrawalRequest::count());
        $this->assertSame(5000, (int) PointTransaction::where('user_id', $user->id)->sum('points'));
    }

    public function test_requests_in_progress_can_be_approved_after_the_method_is_suspended(): void
    {
        $user = $this->member(5000);
        $request = app(WithdrawalService::class)->request($user, 1000, 'gift');

        config(['poifo.exchange_methods.gift.status' => 'suspended']);
        app(WithdrawalService::class)->approve($request, Admin::factory()->create());

        $this->assertSame(WithdrawalRequest::STATUS_APPROVED, $request->fresh()->status);
    }

    public function test_admin_list_filters_by_method_and_shows_removed_methods_by_code(): void
    {
        config(['poifo.exchange_methods.second' => array_merge(config('poifo.exchange_methods.gift'), ['name' => '2つ目のギフト'])]);
        $this->travelTo(now()->startOfMonth()->addDays(1));
        $first = app(WithdrawalService::class)->request($this->member(5000), 1000, 'gift');
        $secondUser = $this->member(5000);
        app(WithdrawalService::class)->request($secondUser, 1000, 'second');
        // 廃止した手作業の銀行振込の申請（設定にない交換先）はコードのまま出る
        WithdrawalRequest::create(['user_id' => $this->member(0)->id, 'exchange_method' => 'bank_transfer', 'points' => 1000, 'yen_per_point' => 1, 'amount_yen' => 1000, 'status' => 'rejected']);
        $month = $first->created_at->format('Y-m');
        $admin = Admin::factory()->create();

        $this->actingAs($admin, 'admin')->asAdminHost()->get("/withdrawals?month={$month}")
            ->assertOk()->assertSee('テスト用ギフト券')->assertSee('2つ目のギフト')->assertSee('bank_transfer');

        $this->actingAs($admin, 'admin')->asAdminHost()->get("/withdrawals?month={$month}&method=gift")
            ->assertOk()->assertSee($first->user->uid)->assertDontSee($secondUser->uid);
    }
}
