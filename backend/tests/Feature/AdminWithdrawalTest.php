<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\PointTransaction;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\Points\PointBalance;
use App\Services\Withdrawals\WithdrawalException;
use App\Services\Withdrawals\WithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\NoRecipientExchangeHandler;
use Tests\TestCase;

/**
 * 管理画面の換金申請（承認・却下）。発行の仕組みはデジタルギフト®の交換先で確かめる（DigitalGiftExchangeTest）ので、
 * ここでは受け取り情報の要らないテスト用の交換先で、申請・審査・却下の共通の流れを見る。
 */
class AdminWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = Admin::factory()->create();
        config(['poifo.exchange_methods.gift' => [
            'name' => 'テスト用ギフト券',
            'short_name' => 'ギフト券',
            'description' => 'テスト用',
            'status' => 'open',
            'sort' => 9,
            'min_points' => 1000,
            'step_points' => 1,
            'max_points' => null,
            'yen_per_point' => 1,
            'review_days' => 7,
            'handler' => NoRecipientExchangeHandler::class,
        ]]);
    }

    private function member(int $points = 5000): User
    {
        $user = User::factory()->create(['display_name' => '山田 太郎']);
        PointTransaction::create(['user_id' => $user->id, 'type' => 'conversion', 'status' => 'confirmed', 'points' => $points]);

        return $user;
    }

    private function service(): WithdrawalService
    {
        return app(WithdrawalService::class);
    }

    public function test_request_deducts_points(): void
    {
        $user = $this->member(5000);

        $request = $this->service()->request($user, 3000, 'gift');

        $this->assertSame(2000, app(PointBalance::class)->for($user)['available']);
        $this->assertSame(3000, $request->amount_yen);
    }

    public function test_request_over_balance_is_refused(): void
    {
        $user = $this->member(1500);

        $this->expectException(WithdrawalException::class);
        $this->service()->request($user, 2000, 'gift');
    }

    public function test_reject_returns_points_and_approve_respects_review_period(): void
    {
        $user = $this->member(5000);
        $request = $this->service()->request($user, 3000, 'gift');

        try {
            $this->service()->approve($request, $this->admin);
            $this->fail('審査期間中は承認できないはず');
        } catch (WithdrawalException) {
        }

        $this->service()->reject($request, $this->admin, '本人確認できず');

        $this->assertSame(5000, app(PointBalance::class)->for($user)['available']);
        $this->assertSame(WithdrawalRequest::STATUS_REJECTED, $request->fresh()->status);
    }

    public function test_admin_can_list_and_approve_and_there_is_no_csv_or_paid_action(): void
    {
        $user = $this->member(5000);
        $this->travelTo(now()->startOfMonth()->addDays(1));
        $request = $this->service()->request($user, 3000, 'gift');
        $this->travel(8)->days();

        $month = $request->created_at->format('Y-m');

        $this->actingAs($this->admin, 'admin')->asAdminHost()
            ->get("/withdrawals?month={$month}")
            ->assertOk()->assertSee('山田 太郎')->assertSee('テスト用ギフト券')
            ->assertDontSee('振込用 CSV');

        $this->actingAs($this->admin, 'admin')->asAdminHost()
            ->post('/withdrawals/bulk', ['action' => 'approve', 'ids' => [$request->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame(WithdrawalRequest::STATUS_APPROVED, $request->fresh()->status);

        // 手作業の「振込済みにする」と振込用 CSV はなくなった
        $this->actingAs($this->admin, 'admin')->asAdminHost()
            ->post('/withdrawals/bulk', ['action' => 'paid', 'ids' => [$request->id]])
            ->assertSessionHasErrors('action');
        $this->actingAs($this->admin, 'admin')->asAdminHost()->get('/withdrawals/export')->assertNotFound();
    }

    public function test_paid_request_cannot_be_rejected(): void
    {
        $user = $this->member(5000);
        $request = $this->service()->request($user, 3000, 'gift');
        $request->forceFill(['status' => WithdrawalRequest::STATUS_PAID, 'paid_at' => now()])->save();

        $this->actingAs($this->admin, 'admin')->asAdminHost()
            ->post('/withdrawals/bulk', ['action' => 'reject', 'ids' => [$request->id]])
            ->assertSessionHasErrors();

        $this->assertSame(WithdrawalRequest::STATUS_PAID, $request->fresh()->status);
        $this->assertSame(2000, app(PointBalance::class)->for($user)['available']);
    }

    public function test_withdrawal_pages_are_not_reachable_from_api_host(): void
    {
        $this->actingAs($this->admin, 'admin')->asApiHost()->get('/withdrawals')->assertNotFound();
    }
}
