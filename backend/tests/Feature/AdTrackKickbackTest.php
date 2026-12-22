<?php

namespace Tests\Feature;

use App\Jobs\SendConversionNotice;
use App\Mail\AdminAlert;
use App\Models\Admin;
use App\Models\Campaign;
use App\Models\Conversion;
use App\Models\PointTransaction;
use App\Models\PostbackLog;
use App\Models\User;
use App\Services\Campaigns\ManualCampaigns;
use App\Services\Conversions\ConversionLedger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** AD.TRACK のキックバック（機能仕様 6.6） */
class AdTrackKickbackTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/postback/test-path-token/adtrack';

    private Campaign $fixed;

    private Campaign $rate;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['poifo.providers.adtrack.incentive_rate' => 60, 'poifo.adtrack.max_points_per_conversion' => 10000]);

        $manual = app(ManualCampaigns::class);
        // 定額 1,000円（会員には 600P）
        $this->fixed = $manual->save(null, $this->data(['external_id' => 'art100', 'revenue_type' => 'fixed_amount', 'reward' => '1000']));
        // 定率 5%（会員には 3%）
        $this->rate = $manual->save(null, $this->data(['external_id' => 'art200', 'revenue_type' => 'fixed_rate', 'reward' => '5']));
    }

    private function data(array $overrides = []): array
    {
        return array_merge([
            'provider' => 'adtrack', 'click_url' => 'https://ad-track.example/ad/p/r?_site=1&_article=1', 'name' => 'AD.TRACK 案件',
            'description' => null, 'conversion_condition' => null, 'category' => 'アプリインストール', 'platform' => null, 'icon_url' => null,
            'external_status' => 'started', 'starts_at' => null, 'ends_at' => null,
        ], $overrides);
    }

    /** AD.TRACK の送信元（phpunit.xml の POIFO_ADTRACK_ALLOWED_IPS） */
    private function fromAdTrack(string $ip = '203.0.113.7'): static
    {
        return $this->asApiHost()->withHeader('x-poifo-viewer-ip', $ip);
    }

    private function params(User $user, array $overrides = []): array
    {
        return array_merge([
            'suid' => $user->uid,
            'sad' => (string) $this->fixed->id,
            'xad' => 'art100',
            'cv_id' => 'atcv-001',
            'price' => '1000',
            'retail' => '',
            'r_date' => '2026-12-18 10:00:00',
        ], $overrides);
    }

    private function send(string $kind, array $params, string $ip = '203.0.113.7')
    {
        return $this->fromAdTrack($ip)->get(self::PATH.'/'.$kind.'?'.http_build_query($params));
    }

    public function test_pending_then_approved_confirms_price_times_rate(): void
    {
        $user = User::factory()->create();

        $this->send('pending', $this->params($user))->assertOk()->assertSee('OK');

        $conversion = Conversion::firstWhere('cv_id', 'atcv-001');
        $this->assertSame('adtrack', $conversion->provider);
        $this->assertSame(Conversion::STATUS_PENDING, $conversion->status);
        $this->assertSame(600, $conversion->points);
        $this->assertSame(600, $conversion->expected_points);
        $this->assertSame('AD.TRACK 案件', $conversion->campaign_name);
        $this->assertSame('art100', $conversion->external_campaign_id);
        $this->assertSame('1000.00', (string) $conversion->net_cost);
        $this->assertSame('2026-12-18 10:00:00', $conversion->cv_at->format('Y-m-d H:i:s'));
        $this->assertSame(PointTransaction::STATUS_PENDING, $conversion->pointTransaction->status);

        $approved = $this->params($user, ['f_date' => '2026-12-25 09:00:00']);
        unset($approved['r_date']);
        $this->send('approved', $approved)->assertOk();

        $conversion->refresh();
        $this->assertSame(Conversion::STATUS_APPROVED, $conversion->status);
        // 承認の通知に発生日時がなくても前の値を残す
        $this->assertSame('2026-12-18 10:00:00', $conversion->cv_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-25 09:00:00', $conversion->authenticated_at->format('Y-m-d H:i:s'));
        $this->assertSame(PointTransaction::STATUS_CONFIRMED, $conversion->pointTransaction->status);
        $this->assertSame(1, PointTransaction::count());

        $log = PostbackLog::latest('id')->first();
        $this->assertSame('adtrack', $log->provider);
        $this->assertSame('granted', $log->result);
        $this->assertSame('approved', $log->params['_kind']);
        $this->assertNull($log->response_code);
    }

    public function test_auto_approval_confirms_at_once_and_retries_are_duplicates(): void
    {
        $user = User::factory()->create();
        $params = $this->params($user, ['date' => '2026-12-18 10:00:00']);
        unset($params['r_date']);

        $this->send('auto', $params)->assertOk();
        $this->send('auto', $params)->assertOk();

        $conversion = Conversion::sole();
        $this->assertSame(Conversion::STATUS_APPROVED, $conversion->status);
        $this->assertSame($conversion->cv_at->toIso8601String(), $conversion->authenticated_at->toIso8601String());
        $this->assertSame(PointTransaction::STATUS_CONFIRMED, PointTransaction::sole()->status);
        $this->assertSame(['granted', 'duplicate'], PostbackLog::orderBy('id')->pluck('result')->all());
    }

    public function test_rejected_after_pending_and_conflict_after_approval_is_recorded(): void
    {
        $user = User::factory()->create();
        $this->send('pending', $this->params($user))->assertOk();
        $rejected = $this->params($user, ['f_date' => '2026-12-25 09:00:00']);
        unset($rejected['r_date']);
        $this->send('rejected', $rejected)->assertOk();
        $this->assertSame(PointTransaction::STATUS_REJECTED, PointTransaction::sole()->status);

        // 否認で確定したあとに承認が届いても台帳は変えず、記録して管理者に知らせる
        $this->send('approved', $rejected)->assertOk();
        $conversion = Conversion::sole();
        $this->assertSame(Conversion::STATUS_REJECTED, $conversion->status);
        $this->assertSame(Conversion::STATUS_APPROVED, $conversion->conflict_status);
        $this->assertSame(PointTransaction::STATUS_REJECTED, PointTransaction::sole()->status);
        Mail::assertQueued(AdminAlert::class);
    }

    public function test_missing_or_malformed_params_get_400(): void
    {
        $user = User::factory()->create();

        $this->send('pending', $this->params($user, ['price' => 'abc']))->assertStatus(400);
        $this->send('pending', $this->params($user, ['cv_id' => '']))->assertStatus(400);
        // 末尾が4種類以外
        $this->send('status', $this->params($user))->assertStatus(400);

        $this->assertSame(0, Conversion::count());
        $this->assertSame(3, PostbackLog::where('result', 'invalid_params')->where('provider', 'adtrack')->count());
        $this->assertStringContainsString('price', PostbackLog::orderBy('id')->first()->error);
        Mail::assertQueued(AdminAlert::class);
    }

    public function test_notice_without_date_uses_the_received_time(): void
    {
        // 2026-12-22 の連携テストで、自動承認の通知に date が付いてこなかった。日時は表示用なので受け取った時刻で受け付ける
        $this->travelTo(CarbonImmutable::parse('2026-12-22 23:55:02', 'Asia/Tokyo'));
        $user = User::factory()->create();

        $auto = $this->params($user, ['cv_id' => 'cv-auto']);
        unset($auto['r_date']);
        $this->send('auto', $auto)->assertOk();
        $c = Conversion::firstWhere('cv_id', 'cv-auto');
        $this->assertSame(Conversion::STATUS_APPROVED, $c->status);
        $this->assertSame('2026-12-22 23:55:02', $c->cv_at->setTimezone('Asia/Tokyo')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-22 23:55:02', $c->authenticated_at->setTimezone('Asia/Tokyo')->format('Y-m-d H:i:s'));
        // 受け取った時刻を受信ログに残す（再処理でも同じ時刻を使う）
        $this->assertArrayHasKey('_received_at', PostbackLog::firstWhere('cv_id', 'cv-auto')->params);

        // クエリで _received_at を送られても使わない
        $forged = $this->params($user, ['cv_id' => 'cv-forged', '_received_at' => '2020-01-01 00:00:00']);
        unset($forged['r_date']);
        $this->send('pending', $forged)->assertOk();
        $this->assertSame('2026-12-22 23:55:02', Conversion::firstWhere('cv_id', 'cv-forged')->cv_at->setTimezone('Asia/Tokyo')->format('Y-m-d H:i:s'));

        // 読めない日時も受け取った時刻にする
        $this->send('pending', $this->params($user, ['cv_id' => 'cv-bad-date', 'r_date' => 'not a date']))->assertOk();
        $this->assertSame('2026-12-22 23:55:02', Conversion::firstWhere('cv_id', 'cv-bad-date')->cv_at->setTimezone('Asia/Tokyo')->format('Y-m-d H:i:s'));
    }

    public function test_wrong_path_or_ip_is_not_found_and_gf_ips_cannot_reach_adtrack(): void
    {
        $user = User::factory()->create();

        $this->fromAdTrack()->get('/postback/wrong-token/adtrack/pending?'.http_build_query($this->params($user)))->assertNotFound();
        // GF Rewards の許可 IP（phpunit.xml）からは AD.TRACK の受け口に届かない
        $this->send('pending', $this->params($user), '192.0.2.10')->assertNotFound();
        // CIDR の範囲内は通る
        $this->send('pending', $this->params($user), '203.0.113.40')->assertOk();

        $this->assertSame(['invalid_path', 'ip_denied', 'pending'], PostbackLog::orderBy('id')->pluck('result')->all());
        $this->assertSame(['adtrack'], PostbackLog::distinct()->pluck('provider')->all());
    }

    public function test_gf_rewards_endpoint_rejects_everything_when_its_list_is_empty_in_production(): void
    {
        config(['poifo.postback.sources.gf_rewards.allowed_ips' => []]);
        $this->app['env'] = 'production';

        $this->fromAdTrack()->get('/postback/test-path-token/gf-rewards?cv_id=x')->assertNotFound();
        $this->assertDatabaseHas('postback_logs', ['provider' => 'gf_rewards', 'result' => 'ip_denied']);
    }

    public function test_unknown_campaign_or_mismatched_ad_id_is_held(): void
    {
        $user = User::factory()->create();

        $this->send('pending', $this->params($user, ['cv_id' => 'a', 'sad' => '99999']))->assertOk();
        $this->send('pending', $this->params($user, ['cv_id' => 'b', 'xad' => 'other']))->assertOk();
        // GF Rewards の案件の ID を sad に入れても AD.TRACK の案件にはならない
        $gf = Campaign::create(['external_id' => 'gfr1', 'name' => 'GF', 'click_url' => 'https://example.com/']);
        $this->send('pending', $this->params($user, ['cv_id' => 'c', 'sad' => (string) $gf->id, 'xad' => 'gfr1']))->assertOk();

        $this->assertSame(['unknown_campaign'], Conversion::distinct()->pluck('hold_reason')->all());
        $this->assertSame(3, PostbackLog::where('result', 'held')->count());
    }

    public function test_fixed_amount_mismatch_is_held_and_approval_does_not_confirm(): void
    {
        $user = User::factory()->create();
        $this->send('pending', $this->params($user, ['price' => '1200']))->assertOk();
        $approved = $this->params($user, ['price' => '1200', 'f_date' => '2026-12-25 09:00:00']);
        $this->send('approved', $approved)->assertOk();

        $conversion = Conversion::sole();
        $this->assertSame('amount_mismatch', $conversion->hold_reason);
        $this->assertSame(720, $conversion->points);
        $this->assertSame(600, $conversion->expected_points);
        $this->assertSame(PointTransaction::STATUS_PENDING, $conversion->pointTransaction->status);

        // 管理者が確かめて解除すると、通知のポイントで確定する
        app(ConversionLedger::class)->releaseHold($conversion->id);
        $this->assertSame(PointTransaction::STATUS_CONFIRMED, $conversion->pointTransaction()->value('status'));
    }

    public function test_rate_campaign_is_checked_against_retail_times_rate(): void
    {
        $user = User::factory()->create();
        $base = ['sad' => (string) $this->rate->id, 'xad' => 'art200'];

        // 購入額 10,000円 × 5% = 500円まで。500円 → 300P
        $this->send('pending', $this->params($user, $base + ['cv_id' => 'ok', 'price' => '500', 'retail' => '10000']))->assertOk();
        $this->send('pending', $this->params($user, $base + ['cv_id' => 'over', 'price' => '500.01', 'retail' => '10000']))->assertOk();
        // 購入額がなければ確かめられないので通す
        $this->send('pending', $this->params($user, $base + ['cv_id' => 'noretail', 'price' => '800']))->assertOk();

        $this->assertNull(Conversion::firstWhere('cv_id', 'ok')->hold_reason);
        $this->assertSame(300, Conversion::firstWhere('cv_id', 'ok')->points);
        $this->assertSame('amount_over_limit', Conversion::firstWhere('cv_id', 'over')->hold_reason);
        $this->assertNull(Conversion::firstWhere('cv_id', 'noretail')->hold_reason);
        $this->assertSame(480, Conversion::firstWhere('cv_id', 'noretail')->points);
    }

    public function test_points_over_the_cap_are_held(): void
    {
        config(['poifo.adtrack.max_points_per_conversion' => 500]);
        $user = User::factory()->create();

        $this->send('pending', $this->params($user))->assertOk();

        $this->assertSame('amount_over_cap', Conversion::sole()->hold_reason);
        $this->assertSame('1件の付与の上限を超過', Conversion::HOLD_REASONS['amount_over_cap']);
    }

    public function test_points_are_rounded_down(): void
    {
        $user = User::factory()->create();
        $campaign = app(ManualCampaigns::class)->save(null, $this->data(['external_id' => 'art300', 'revenue_type' => 'fixed_amount', 'reward' => '999.99']));

        $this->send('pending', $this->params($user, ['sad' => (string) $campaign->id, 'xad' => 'art300', 'price' => '999.99']))->assertOk();

        // 999.99 × 60% = 599.994 → 599P
        $this->assertSame(599, Conversion::sole()->points);
        $this->assertSame(599, $campaign->fresh()->max_points);
    }

    public function test_campaign_rate_is_used_for_points(): void
    {
        $user = User::factory()->create();
        $campaign = app(ManualCampaigns::class)->save(null, $this->data(['external_id' => 'art400', 'revenue_type' => 'fixed_amount', 'reward' => '1000', 'incentive_rate' => '75']));
        $this->assertSame(750, $campaign->max_points);

        $this->send('pending', $this->params($user, ['sad' => (string) $campaign->id, 'xad' => 'art400']))->assertOk();

        $conversion = Conversion::sole();
        $this->assertSame(750, $conversion->points);
        $this->assertSame(750, $conversion->expected_points);
        $this->assertNull($conversion->hold_reason);
    }

    public function test_unknown_member_is_held_and_can_be_assigned(): void
    {
        $this->send('pending', array_merge($this->params(User::factory()->make()), ['suid' => 'unknown-uid']))->assertOk();
        $conversion = Conversion::sole();
        $this->assertSame('unknown_user', $conversion->hold_reason);

        $member = User::factory()->create();
        $result = app(ConversionLedger::class)->assignMemberAndRelease($conversion->id, $member);

        $this->assertTrue($result['released']);
        $this->assertSame($member->id, $conversion->fresh()->user_id);
        $this->assertSame(PointTransaction::STATUS_PENDING, $result['transaction_status']);
    }

    public function test_withdrawn_member_is_recorded_without_points(): void
    {
        $user = User::factory()->withdrawn()->create();

        $this->send('pending', $this->params($user))->assertOk();

        $this->assertSame(1, Conversion::count());
        $this->assertSame(0, PointTransaction::count());
        $this->assertSame('withdrawn_user', PostbackLog::sole()->result);
    }

    public function test_conversion_notice_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();

        $this->send('pending', $this->params($user))->assertOk();

        Queue::assertPushed(SendConversionNotice::class);
    }

    public function test_failed_kickback_can_be_reprocessed_from_admin(): void
    {
        $user = User::factory()->create();
        $params = $this->params($user) + ['_kind' => 'pending'];
        $log = PostbackLog::create(['provider' => 'adtrack', 'method' => 'GET', 'params' => $params, 'cv_id' => 'atcv-001', 'result' => 'error']);
        $this->assertCount(1, PostbackLog::unresolvedErrors());

        $admin = Admin::factory()->create();
        $this->actingAs($admin, 'admin')->asAdminHost()->post("/postbacks/{$log->id}/reprocess")->assertRedirect();

        $this->assertSame(Conversion::STATUS_PENDING, Conversion::sole()->status);
        $this->assertSame('pending', PostbackLog::latest('id')->first()->result);
        $this->assertCount(0, PostbackLog::unresolvedErrors());
    }

    public function test_kickback_is_not_on_the_admin_host(): void
    {
        $user = User::factory()->create();

        $this->asAdminHost()->withHeader('x-poifo-viewer-ip', '203.0.113.7')
            ->get(self::PATH.'/pending?'.http_build_query($this->params($user)))->assertNotFound();
        $this->assertSame(0, Conversion::count());
    }
}
