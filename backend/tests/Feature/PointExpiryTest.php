<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\PointTransaction;
use App\Models\User;
use App\Services\Points\PointBalance;
use App\Services\Points\PointExpiry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** ポイントの有効期限（機能仕様 5.3、利用規約11条） */
class PointExpiryTest extends TestCase
{
    use RefreshDatabase;

    private function add(User $user, string $type, int $points, string $status = PointTransaction::STATUS_CONFIRMED): PointTransaction
    {
        return PointTransaction::create([
            'user_id' => $user->id,
            'type' => $type,
            'status' => $status,
            'points' => $points,
            'confirmed_at' => $status === PointTransaction::STATUS_CONFIRMED ? now() : null,
        ]);
    }

    private function available(User $user): int
    {
        return app(PointBalance::class)->for($user)['available'];
    }

    public function test_confirmed_earning_extends_but_pending_and_refund_do_not(): void
    {
        $user = User::factory()->create();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $pending = $this->add($user, PointTransaction::TYPE_CONVERSION, 500, PointTransaction::STATUS_PENDING);
        $this->assertNull($user->fresh()->last_point_earned_at);

        Carbon::setTestNow('2026-12-05 10:00:00');
        // 判定中から確定になったときに延びる
        $pending->forceFill(['status' => PointTransaction::STATUS_CONFIRMED, 'confirmed_at' => now()])->save();
        $this->assertSame('2026-12-05 10:00:00', $user->fresh()->last_point_earned_at->toDateTimeString());
        $this->assertSame('2027-06-03', $user->fresh()->pointsExpireOn()->toDateString());

        Carbon::setTestNow('2026-12-10 10:00:00');
        // 換金の取り消しで戻ったポイント・マイナスの調整では延びない
        $this->add($user, PointTransaction::TYPE_WITHDRAWAL_REFUND, 300);
        $this->add($user, PointTransaction::TYPE_ADJUSTMENT, -10);
        $this->assertSame('2026-12-05 10:00:00', $user->fresh()->last_point_earned_at->toDateTimeString());

        // イベント・紹介・プラスの調整では延びる
        $this->add($user, PointTransaction::TYPE_EVENT_REWARD, 100);
        $this->assertSame('2026-12-10 10:00:00', $user->fresh()->last_point_earned_at->toDateTimeString());
    }

    public function test_expire_due_after_180_days_and_only_once(): void
    {
        Carbon::setTestNow('2026-01-01 12:00:00');
        $user = User::factory()->create();
        $this->add($user, PointTransaction::TYPE_CONVERSION, 1500);
        $other = User::factory()->create();
        $this->add($other, PointTransaction::TYPE_CONVERSION, 800);

        // 期限の日（1/1 + 180日 = 6/30）の間はまだ使える
        Carbon::setTestNow('2026-06-30 23:00:00');
        $this->assertSame(0, app(PointExpiry::class)->expireDue());
        $this->assertSame(1500, $this->available($user));

        // 次の日に失効する。期限内に獲得した会員は失効しない
        Carbon::setTestNow('2026-06-15 09:00:00');
        $this->add($other, PointTransaction::TYPE_REFERRAL, 50);
        Carbon::setTestNow('2026-07-01 03:10:00');
        $this->artisan('points:expire')->assertSuccessful();

        $this->assertSame(0, $this->available($user));
        $this->assertSame(850, $this->available($other));
        $row = PointTransaction::where('user_id', $user->id)->where('type', PointTransaction::TYPE_EXPIRY)->sole();
        $this->assertSame(-1500, $row->points);
        $this->assertStringContainsString('2026/06/30', (string) $row->description);
        $this->assertTrue(AdminAuditLog::where('action', 'points.expired')->where('target_id', $user->id)->exists());

        // 2回目は何もしない（0P になっている）
        $this->assertSame(0, app(PointExpiry::class)->expireDue());
        $this->assertSame(1, PointTransaction::where('type', PointTransaction::TYPE_EXPIRY)->count());
    }

    public function test_withdrawn_member_is_skipped_and_me_shows_expiry(): void
    {
        Carbon::setTestNow('2026-01-01 12:00:00');
        $withdrawn = User::factory()->withdrawn()->create();
        $this->add($withdrawn, PointTransaction::TYPE_CONVERSION, 1000);
        $user = User::factory()->create();

        $this->actingAs($user)->asApiHost()->getJson('/v1/me')->assertOk()->assertJsonPath('data.points_expire_on', null);
        $this->add($user, PointTransaction::TYPE_CONVERSION, 1000);
        // 実際のリクエストでは会員を DB から読み直すので、テストでも読み直した会員でログインする
        $this->actingAs($user->fresh())->asApiHost()->getJson('/v1/me')->assertOk()->assertJsonPath('data.points_expire_on', '2026-06-30');

        Carbon::setTestNow('2026-08-01 03:10:00');
        app(PointExpiry::class)->expireDue();

        $this->assertSame(0, PointTransaction::where('user_id', $withdrawn->id)->where('type', PointTransaction::TYPE_EXPIRY)->count());
        // 0P になったら期限は出さない
        $this->actingAs($user->fresh())->asApiHost()->getJson('/v1/me')->assertOk()->assertJsonPath('data.points_expire_on', null);
    }
}
