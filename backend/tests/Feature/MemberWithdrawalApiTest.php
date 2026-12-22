<?php

namespace Tests\Feature;

use App\Models\PointTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 会員の換金申請 API（交換先はデジタルギフト®だけ。口座の登録はない）。
 */
class MemberWithdrawalApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'poifo.exchange_methods.digital_gift.status' => 'open',
            'poifo.exchange_methods.digital_gift.purchase_id' => str_repeat('b', 40),
            'poifo.exchange_methods.digital_gift.denominations' => '1000-10000/500',
        ]);
    }

    private function member(int $points): User
    {
        $user = User::factory()->create();
        PointTransaction::create(['user_id' => $user->id, 'type' => 'conversion', 'status' => 'confirmed', 'points' => $points]);

        return $user;
    }

    public function test_member_requests_withdrawal_and_sees_history(): void
    {
        $user = $this->member(2500);

        $this->actingAs($user)->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 2000, 'method' => 'digital_gift'])
            ->assertCreated()->assertJsonPath('data.amount_yen', 2000)->assertJsonMissingPath('data.payment_schedule');

        $this->actingAs($user)->asApiHost()->getJson('/v1/me/withdrawals')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'requested')
            ->assertJsonPath('data.0.exchange_method', 'digital_gift')
            ->assertJsonPath('meta.available_points', 500)
            ->assertJsonMissingPath('meta.has_bank_account');
    }

    public function test_method_is_required(): void
    {
        $this->actingAs($this->member(2500))->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 2000])
            ->assertUnprocessable()->assertJsonValidationErrors('method');
    }

    public function test_withdrawal_errors_are_returned_as_validation_errors(): void
    {
        $this->actingAs($this->member(500))->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 2000, 'method' => 'digital_gift'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.points.0', '利用可能なポイントが足りません。');
    }

    public function test_withdrawal_api_requires_login_and_bank_account_api_is_gone(): void
    {
        $this->asApiHost()->getJson('/v1/me/withdrawals')->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user)->asApiHost()->getJson('/v1/me/bank-account')->assertNotFound();
        $this->actingAs($user)->asApiHost()->putJson('/v1/me/bank-account', [])->assertNotFound();
    }

    public function test_withdrawal_requests_are_limited_per_member(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($user)->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 2000, 'method' => 'digital_gift'])->assertStatus(422);
        }
        $this->actingAs($user)->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 2000, 'method' => 'digital_gift'])->assertTooManyRequests();
    }
}
