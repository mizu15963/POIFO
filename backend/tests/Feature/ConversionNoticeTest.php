<?php

namespace Tests\Feature;

use App\Jobs\SendConversionNotice;
use App\Mail\ConversionNoticeMail;
use App\Models\Campaign;
use App\Models\Conversion;
use App\Models\User;
use App\Services\GfRewards\PostbackHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

// 会員への成果のお知らせメール（機能仕様 6.4）
class ConversionNoticeTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/postback/test-path-token/gf-rewards';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        Campaign::create([
            'external_id' => 'gfr1',
            'name' => 'テスト案件',
            'click_url' => 'https://example.com/click',
            'conversion_actions' => [
                ['conversion_action_id' => 'gfr100', 'incentive' => ['amount' => 300]],
                ['conversion_action_id' => 'gfr000', 'incentive' => ['amount' => 0]],
            ],
        ]);
    }

    private function params(User $user, array $overrides = []): array
    {
        $params = array_merge([
            'user_id' => $user->uid,
            'cv_id' => 'cv-001',
            'cv_action_id' => 'gfr100',
            'cv_action_name' => 'レベル10到達',
            'campaign_id' => 'gfr1',
            'campaign_name' => 'テストゲーム',
            'cv_datetime' => '2026-11-20T10:00:00+09:00',
            'cv_authenticated_datetime' => '',
            'cv_status' => 0,
            'incentive_amount' => 300,
            'net_cost' => 400,
        ], $overrides);
        $params['hash'] = PostbackHandler::hash('test', $params);

        return $params;
    }

    private function send(array $params)
    {
        return $this->asApiHost()->withHeader('x-poifo-viewer-ip', '192.0.2.10')
            ->get(self::PATH.'?'.http_build_query($params));
    }

    private function sentNotices(): Collection
    {
        return Mail::sent(ConversionNoticeMail::class);
    }

    public function test_pending_and_approved_each_send_one_notice_to_the_verified_address(): void
    {
        $user = User::factory()->create(['email' => 'member@example.com']);

        $this->send($this->params($user))->assertOk()->assertContent('0');
        // 同じ状態の再通知（リトライ）では送らない
        $this->send($this->params($user))->assertOk();

        $this->assertCount(1, $this->sentNotices());
        Mail::assertSent(ConversionNoticeMail::class, function (ConversionNoticeMail $mail) {
            $mail->assertSeeInText('テストゲーム');
            $mail->assertSeeInText('レベル10到達');
            $mail->assertSeeInText('300P');
            $mail->assertSeeInText('判定中のポイントは交換に使えません');
            $mail->assertSeeInText('2026年11月20日 10:00');
            $mail->assertSeeInText('/mypage/points/');
            $mail->assertSeeInText('ポイフォ運営事務局');

            return $mail->hasTo('member@example.com')
                && $mail->envelope()->subject === '【ポイフォ】ポイントが判定中になりました';
        });

        $this->send($this->params($user, ['cv_status' => 1]))->assertOk()->assertContent('1');
        $this->send($this->params($user, ['cv_status' => 1]))->assertOk();

        $this->assertCount(2, $this->sentNotices());
        Mail::assertSent(ConversionNoticeMail::class, fn ($mail) => $mail->envelope()->subject === '【ポイフォ】ポイントが確定しました');
        $this->assertSame('approved', Conversion::first()->notified_status);
    }

    public function test_each_intermediate_conversion_point_sends_its_own_notice(): void
    {
        $user = User::factory()->create();

        $this->send($this->params($user, ['cv_id' => 'cv-a', 'cv_status' => 1]))->assertOk();
        $this->send($this->params($user, ['cv_id' => 'cv-b', 'cv_status' => 1]))->assertOk();

        $this->assertCount(2, $this->sentNotices());
    }

    public function test_rejection_sends_a_rejected_notice(): void
    {
        $user = User::factory()->create();

        $this->send($this->params($user, ['cv_status' => 2, 'campaign_name' => 'A&B "ゲーム"']))->assertOk();

        Mail::assertSent(ConversionNoticeMail::class, function (ConversionNoticeMail $mail) {
            $mail->assertSeeInText('広告主が否認しました');
            // テキストメールなので、案件名の記号を HTML エスケープしない
            $mail->assertSeeInText('A&B "ゲーム"', false);

            return $mail->envelope()->subject === '【ポイフォ】ポイントが否認されました';
        });
    }

    public function test_zero_point_conversions_and_rejections_are_sent(): void
    {
        $user = User::factory()->create();
        $this->send($this->params($user))->assertOk();
        // 否認の通知の額が0で届いても、判定中を知らせた成果なら否認も知らせる（ポイントの行は出さない）
        $this->send($this->params($user, ['cv_status' => 2, 'incentive_amount' => 0]))->assertOk();

        $this->assertCount(2, $this->sentNotices());
        Mail::assertSent(ConversionNoticeMail::class, function (ConversionNoticeMail $mail) {
            if ($mail->status !== 'rejected') {
                return false;
            }
            $mail->assertDontSeeInText("■ ポイント\n");

            return true;
        });

        // 0ポイントの成果も送る（2026-12-24 yamada さん）
        $this->send($this->params($user, ['cv_id' => 'cv-zero', 'cv_action_id' => 'gfr000', 'incentive_amount' => 0]))->assertOk();
        $this->assertCount(3, $this->sentNotices());
        Mail::assertSent(ConversionNoticeMail::class, fn (ConversionNoticeMail $mail) => $mail->status === 'pending' && $mail->points === 0
            && str_contains($mail->render(), "■ ポイント\n0P"));
    }

    public function test_no_notice_for_held_unverified_opted_out_or_suspended(): void
    {
        $user = User::factory()->create();

        // 保留（案件情報とポイント数が合わない）
        $this->send($this->params($user, ['cv_id' => 'cv-held', 'incentive_amount' => 999]))->assertOk();
        $this->assertNotNull(Conversion::firstWhere('cv_id', 'cv-held')->hold_reason);

        // 確認待ち・未登録
        $unverified = User::factory()->withoutEmail()->create();
        $this->send($this->params($unverified, ['cv_id' => 'cv-unverified']))->assertOk();

        // 受け取りをオフにした会員
        $optedOut = User::factory()->create();
        $optedOut->forceFill(['email_conversion_notice' => false])->save();
        $this->send($this->params($optedOut, ['cv_id' => 'cv-optout']))->assertOk();

        // 停止中の会員
        $suspended = User::factory()->create(['status' => User::STATUS_SUSPENDED]);
        $this->send($this->params($suspended, ['cv_id' => 'cv-suspended']))->assertOk();

        $this->assertCount(0, $this->sentNotices());
    }

    public function test_releasing_a_hold_sends_the_current_status(): void
    {
        $user = User::factory()->create();
        $this->send($this->params($user, ['cv_status' => 1, 'incentive_amount' => 999]))->assertOk()->assertContent('0');
        $this->assertCount(0, $this->sentNotices());

        app(PostbackHandler::class)->releaseHold(Conversion::first()->id);

        $this->assertCount(1, $this->sentNotices());
        Mail::assertSent(ConversionNoticeMail::class, fn ($mail) => $mail->envelope()->subject === '【ポイフォ】ポイントが確定しました');
    }

    public function test_a_late_job_sends_the_latest_status_only_once(): void
    {
        $user = User::factory()->create();
        $conversion = Conversion::create([
            'provider' => 'gf_rewards', 'cv_id' => 'cv-late', 'user_id' => $user->id, 'external_user_id' => $user->uid,
            'status' => Conversion::STATUS_APPROVED, 'points' => 300, 'campaign_name' => 'テストゲーム', 'last_payload' => [],
        ]);

        // 判定中のときに入ったジョブと確定のときに入ったジョブが、どちらも確定の後に動いた
        (new SendConversionNotice($conversion->id))->handle();
        (new SendConversionNotice($conversion->id))->handle();

        $this->assertCount(1, $this->sentNotices());
        Mail::assertSent(ConversionNoticeMail::class, fn ($mail) => $mail->envelope()->subject === '【ポイフォ】ポイントが確定しました');
    }

    public function test_failed_send_releases_the_claim_so_the_queue_can_retry(): void
    {
        $user = User::factory()->create();
        $conversion = Conversion::create([
            'provider' => 'gf_rewards', 'cv_id' => 'cv-fail', 'user_id' => $user->id, 'external_user_id' => $user->uid,
            'status' => Conversion::STATUS_PENDING, 'points' => 300, 'last_payload' => [],
        ]);

        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SES down'));

        try {
            (new SendConversionNotice($conversion->id))->handle();
            $this->fail('例外が投げられていない');
        } catch (\RuntimeException) {
        }

        $this->assertNull($conversion->refresh()->notified_status);
    }

    public function test_member_can_turn_conversion_notice_off_and_me_returns_it(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->asApiHost()->getJson('/v1/me')
            ->assertOk()->assertJsonPath('data.email_conversion_notice', true);

        $this->actingAs($user)->asApiHost()->putJson('/v1/me/email/settings', ['conversion_notice' => false])
            ->assertOk()
            ->assertJsonPath('data.email_conversion_notice', false)
            ->assertJsonPath('data.email_marketing_opt_in', false);
        $this->assertFalse($user->refresh()->email_conversion_notice);

        // どちらも送らないと 422
        $this->actingAs($user)->asApiHost()->putJson('/v1/me/email/settings', [])->assertUnprocessable();
    }
}
