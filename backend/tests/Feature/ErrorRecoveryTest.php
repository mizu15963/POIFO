<?php

namespace Tests\Feature;

use App\Mail\AdminAlert;
use App\Models\Admin;
use App\Models\Campaign;
use App\Models\Conversion;
use App\Models\PointTransaction;
use App\Models\PostbackLog;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\GfRewards\PostbackHandler;
use App\Services\Referrals\ReferralService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

// エラー時の補填（2026-12-17）: 処理失敗の再処理・会員不明の保留に会員を付ける・確定後の状態の食い違い・
// LINE 新規登録のトランザクション・管理画面トップの件数
class ErrorRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/postback/test-path-token/gf-rewards';

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['poifo.alert_emails' => ['ops@poifo.test']]);
        $this->admin = Admin::factory()->create();

        Campaign::create([
            'external_id' => 'gfr1',
            'name' => 'テスト案件',
            'click_url' => 'https://example.com/click',
            'conversion_actions' => [['conversion_action_id' => 'gfr100', 'incentive' => ['amount' => 300]]],
        ]);
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin, 'admin')->asAdminHost();
    }

    private function params(string $uid, array $overrides = []): array
    {
        $params = array_merge([
            'user_id' => $uid,
            'cv_id' => 'cv-001',
            'cv_action_id' => 'gfr100',
            'cv_action_name' => 'アプリインストール',
            'campaign_id' => 'gfr1',
            'campaign_name' => 'テスト案件',
            'cv_datetime' => '2026-12-17T10:00:00+09:00',
            'cv_status' => 1,
            'incentive_amount' => 300,
        ], $overrides);
        $params['hash'] = PostbackHandler::hash('test', $params);

        return $params;
    }

    private function send(array $params)
    {
        return $this->asApiHost()->withHeader('x-poifo-viewer-ip', '192.0.2.10')->get(self::PATH.'?'.http_build_query($params));
    }

    /** 処理中に例外が起きた受信ログ（DB の一時エラーなどを想定） */
    private function failedLog(array $params): PostbackLog
    {
        return PostbackLog::create([
            'provider' => 'gf_rewards', 'method' => 'GET', 'ip_address' => '192.0.2.10', 'params' => $params,
            'cv_id' => $params['cv_id'], 'hash_valid' => true, 'result' => 'error', 'error' => 'SQLSTATE[HY000] 一時エラー',
        ]);
    }

    // (1) 処理失敗の再処理

    public function test_failed_postback_can_be_reprocessed_once_and_is_audited(): void
    {
        $user = User::factory()->create();
        $log = $this->failedLog($this->params($user->uid));

        $this->admin()->get("/postbacks/{$log->id}")->assertOk()->assertSee('この通知を再処理する');

        $this->admin()->post("/postbacks/{$log->id}/reprocess")->assertRedirect()->assertSessionHas('status');

        $this->assertDatabaseHas('point_transactions', ['user_id' => $user->id, 'status' => 'confirmed', 'points' => 300]);
        $log->refresh();
        $this->assertNotNull($log->reprocessed_at);
        $this->assertSame($this->admin->id, $log->reprocessed_by_admin_id);
        $newLog = PostbackLog::find($log->reprocess_log_id);
        $this->assertSame(['granted', PostbackLog::METHOD_REPROCESS], [$newLog->result, $newLog->method]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'postback.reprocess', 'target_id' => $log->id]);

        // 2回目は受け付けない（二重付与しない）
        $this->admin()->post("/postbacks/{$log->id}/reprocess")->assertSessionHasErrors('log');
        $this->assertSame(1, PointTransaction::count());
    }

    public function test_reprocess_after_the_asp_retry_succeeded_is_only_a_duplicate(): void
    {
        $user = User::factory()->create();
        $params = $this->params($user->uid);
        $log = $this->failedLog($params);
        $this->assertCount(1, PostbackLog::unresolvedErrors());

        $this->send($params)->assertContent('1'); // ASP のリトライで反映
        $this->assertCount(0, PostbackLog::unresolvedErrors());

        $this->admin()->post("/postbacks/{$log->id}/reprocess")->assertRedirect();

        $this->assertSame('duplicate', PostbackLog::find($log->fresh()->reprocess_log_id)->result);
        $this->assertSame(1, PointTransaction::count());
    }

    public function test_only_failed_logs_can_be_reprocessed(): void
    {
        $user = User::factory()->create();
        $this->send($this->params($user->uid))->assertContent('1');
        $log = PostbackLog::first();

        $this->admin()->post("/postbacks/{$log->id}/reprocess")->assertSessionHasErrors('log');
        $this->asApiHost()->post("/postbacks/{$log->id}/reprocess")->assertNotFound();
    }

    public function test_reprocess_checks_the_hash_again(): void
    {
        $user = User::factory()->create();
        $params = $this->params($user->uid);
        $params['hash'] = str_repeat('0', 64);
        $log = $this->failedLog($params);

        $this->admin()->post("/postbacks/{$log->id}/reprocess")->assertRedirect();

        $this->assertSame('invalid_hash', PostbackLog::find($log->fresh()->reprocess_log_id)->result);
        $this->assertSame(0, PointTransaction::count());
    }

    // (2) 会員不明の保留に会員を付ける

    public function test_unknown_user_conversion_can_be_assigned_to_a_member(): void
    {
        $this->send($this->params('LOST-UID'))->assertContent('0');
        $conversion = Conversion::firstWhere('cv_id', 'cv-001');
        $this->assertSame('unknown_user', $conversion->hold_reason);

        $this->admin()->get('/conversions/held')->assertOk()->assertSee('この会員に付けて解除');

        $member = User::factory()->create();
        $this->admin()->post("/conversions/{$conversion->id}/assign", ['member_uid' => $member->uid])->assertSessionHas('status');

        $conversion->refresh();
        $this->assertSame([$member->id, null, 'LOST-UID'], [$conversion->user_id, $conversion->hold_reason, $conversion->external_user_id]);
        $this->assertDatabaseHas('point_transactions', ['conversion_id' => $conversion->id, 'user_id' => $member->id, 'status' => 'confirmed']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'conversion.assign_member', 'target_id' => $conversion->id]);

        // ASP のリトライが来ても、付けた会員から外れない・二重にならない
        $this->send($this->params('LOST-UID'))->assertContent('1');
        $this->assertSame($member->id, $conversion->fresh()->user_id);
        $this->assertSame(1, PointTransaction::count());
    }

    public function test_assigned_pending_conversion_is_confirmed_by_the_later_approval(): void
    {
        $this->send($this->params('LOST-UID', ['cv_status' => 0]))->assertContent('0');
        $conversion = Conversion::firstWhere('cv_id', 'cv-001');
        $member = User::factory()->create();

        $this->admin()->post("/conversions/{$conversion->id}/assign", ['member_uid' => $member->uid]);
        $this->assertDatabaseHas('point_transactions', ['conversion_id' => $conversion->id, 'status' => 'pending']);

        $this->send($this->params('LOST-UID', ['cv_status' => 1]))->assertContent('1');
        $this->assertDatabaseHas('point_transactions', ['conversion_id' => $conversion->id, 'user_id' => $member->id, 'status' => 'confirmed']);
    }

    public function test_assigned_conversion_stays_held_when_it_does_not_match_the_campaign(): void
    {
        $this->send($this->params('LOST-UID', ['incentive_amount' => 9999]))->assertContent('0');
        $conversion = Conversion::firstWhere('cv_id', 'cv-001');
        $member = User::factory()->create();

        $this->admin()->post("/conversions/{$conversion->id}/assign", ['member_uid' => $member->uid])->assertSessionHas('status');

        $conversion->refresh();
        $this->assertSame([$member->id, 'amount_mismatch'], [$conversion->user_id, $conversion->hold_reason]);
        $this->assertDatabaseHas('point_transactions', ['conversion_id' => $conversion->id, 'status' => 'pending']);
    }

    public function test_assign_is_refused_for_unknown_withdrawn_members_and_other_holds(): void
    {
        $this->send($this->params('LOST-UID'));
        $conversion = Conversion::firstWhere('cv_id', 'cv-001');

        $this->admin()->post("/conversions/{$conversion->id}/assign", ['member_uid' => 'NOPE'])->assertSessionHasErrors('member_uid');
        $withdrawn = User::factory()->withdrawn()->create();
        $this->admin()->post("/conversions/{$conversion->id}/assign", ['member_uid' => $withdrawn->uid])->assertSessionHasErrors('conversion');
        $this->assertNull($conversion->fresh()->user_id);

        $user = User::factory()->create();
        $this->send($this->params($user->uid, ['cv_id' => 'cv-002', 'incentive_amount' => 9999]));
        $mismatch = Conversion::firstWhere('cv_id', 'cv-002');
        $this->admin()->post("/conversions/{$mismatch->id}/assign", ['member_uid' => User::factory()->create()->uid])->assertSessionHasErrors('conversion');
        $this->assertSame($user->id, $mismatch->fresh()->user_id);
    }

    // (3) 確定後に違う状態の通知

    public function test_rejection_after_approval_is_recorded_alerted_and_does_not_change_the_ledger(): void
    {
        $user = User::factory()->create();
        $this->send($this->params($user->uid))->assertContent('1');

        $this->send($this->params($user->uid, ['cv_status' => 2]))->assertOk()->assertContent('1');

        $conversion = Conversion::firstWhere('cv_id', 'cv-001');
        $this->assertSame(['approved', 'rejected'], [$conversion->status, $conversion->conflict_status]);
        $this->assertDatabaseHas('point_transactions', ['conversion_id' => $conversion->id, 'status' => 'confirmed']);
        $this->assertSame('status_conflict', PostbackLog::latest('id')->first()->result);
        Mail::assertQueued(AdminAlert::class);

        $this->admin()->get('/')->assertSee('確定後に違う状態の通知が届いた成果');
        $this->admin()->get('/conversions/held')->assertSee('確認済みにする');

        $this->admin()->post("/conversions/{$conversion->id}/resolve-conflict")->assertSessionHas('status');
        $this->assertNull($conversion->fresh()->conflict_status);
        $this->assertDatabaseHas('point_transactions', ['conversion_id' => $conversion->id, 'status' => 'confirmed']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'conversion.resolve_conflict', 'target_id' => $conversion->id]);
    }

    public function test_approval_after_rejection_is_recorded_without_granting(): void
    {
        $user = User::factory()->create();
        $this->send($this->params($user->uid, ['cv_status' => 2]))->assertContent('0');
        $this->send($this->params($user->uid, ['cv_status' => 1]))->assertContent('0');

        $this->assertSame('approved', Conversion::first()->conflict_status);
        $this->assertDatabaseMissing('point_transactions', ['status' => 'confirmed']);
    }

    public function test_late_pending_retry_and_same_status_are_not_conflicts(): void
    {
        $user = User::factory()->create();
        $this->send($this->params($user->uid))->assertContent('1');
        $this->send($this->params($user->uid, ['cv_status' => 0]))->assertContent('1');
        $this->send($this->params($user->uid))->assertContent('1');

        $this->assertNull(Conversion::first()->conflict_status);
        $this->assertSame(['granted', 'duplicate', 'duplicate'], PostbackLog::orderBy('id')->pluck('result')->all());
    }

    // (4) LINE 新規登録

    public function test_line_registration_is_rolled_back_when_attaching_the_referrer_fails(): void
    {
        config(['poifo.line.channel_id' => '1', 'poifo.line.channel_secret' => 's', 'poifo.line.redirect_uri' => 'https://api.poifo.test/auth/line/callback']);
        $referrer = User::factory()->create();
        $code = app(ReferralService::class)->codeFor($referrer);
        Http::fake([
            'api.line.me/oauth2/v2.1/token' => Http::response(['id_token' => 'x']),
            'api.line.me/oauth2/v2.1/verify' => Http::response(['sub' => 'Unew', 'name' => '新しい人']),
        ]);

        $this->partialMock(ReferralService::class, function ($mock) {
            // 1回目だけ失敗させ、2回目は本来の処理を通す
            $mock->shouldReceive('attachOnRegistration')->once()->andThrow(new RuntimeException('DB error'));
            $mock->shouldReceive('attachOnRegistration')->once()->passthru();
        });
        $this->asApiHost()->withSession(['line_login' => ['state' => 'st', 'nonce' => 'nn', 'ref' => $code]])
            ->get('/auth/line/callback?code=c&state=st')->assertServerError();
        $this->assertNull(User::firstWhere('line_user_id', 'Unew'));

        // やり直すと新規登録として紹介元が付く
        $this->asApiHost()->withSession(['line_login' => ['state' => 'st', 'nonce' => 'nn', 'ref' => $code]])
            ->get('/auth/line/callback?code=c&state=st')->assertRedirect('https://poifo.test/welcome/?new=1');
        $this->assertSame($referrer->id, User::firstWhere('line_user_id', 'Unew')->referred_by_user_id);
    }

    // (5) 管理画面トップの件数

    public function test_home_shows_counts_that_need_attention(): void
    {
        $this->admin()->get('/')->assertOk()->assertSee('対応が必要なエラーはありません');

        $user = User::factory()->create();
        $log = $this->failedLog($this->params($user->uid));
        WithdrawalRequest::create([
            'user_id' => $user->id, 'status' => WithdrawalRequest::STATUS_APPROVED, 'exchange_method' => 'digital_gift',
            'points' => 1000, 'amount_yen' => 1000, 'fee_yen' => 0, 'yen_per_point' => 1, 'gift_error' => 'デポジット不足',
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => 'u-1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now(),
        ]);

        $this->admin()->get('/')->assertOk()
            ->assertSee('処理に失敗した成果通知')
            ->assertSee('#'.$log->id)
            ->assertSee('デジタルギフトの発行エラー')
            ->assertSee('失敗したジョブ');
    }
}
