<?php

namespace Tests\Feature;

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
use Tests\TestCase;

/** afb のリアルタイムポストバック（機能仕様 6.7） */
class AfbPostbackTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/postback/test-afb-token/afb';

    private Campaign $fixed;

    private Campaign $rate;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['poifo.providers.afb.incentive_rate' => 60, 'poifo.afb.max_points_per_conversion' => 10000]);

        // 定額 1,000円（会員には 600P）と、定率 5%（会員には 3%）
        $this->fixed = $this->campaign(['external_id' => '100', 'revenue_type' => 'fixed_amount', 'reward' => '1000']);
        $this->rate = $this->campaign(['external_id' => '200', 'revenue_type' => 'fixed_rate', 'reward' => '5']);
    }

    private function campaign(array $overrides): Campaign
    {
        [$data, $errors] = ManualCampaigns::validate(array_merge([
            'provider' => 'afb', 'click_url' => 'https://afb.example/visit.php?a=00&p=00', 'name' => 'afb 案件',
            'category' => 'アプリインストール', 'external_status' => 'started',
        ], $overrides));
        $this->assertSame([], $errors);

        return app(ManualCampaigns::class)->save(null, $data);
    }

    private function params(User $user, array $overrides = [], ?Campaign $campaign = null): array
    {
        $campaign ??= $this->fixed;

        return array_merge([
            'paid' => $user->uid.$campaign->id,
            'adid' => $campaign->external_id,
            'time' => '2026-12-23 10:00:00',
            'price' => '1000',
            'judge' => '0',
            'u' => 'afb-001',
        ], $overrides);
    }

    private function send(array $params, string $ip = '203.0.113.100', string $path = self::PATH)
    {
        return $this->asApiHost()->withHeader('x-poifo-viewer-ip', $ip)->get($path.'?'.http_build_query($params));
    }

    public function test_go_adds_paid_that_comes_back_in_the_postback(): void
    {
        $user = User::factory()->create();

        $location = $this->actingAs($user)->asApiHost()->get("/go/{$this->fixed->id}")->assertRedirect()->headers->get('Location');

        $this->assertSame('https://afb.example/visit.php?a=00&p=00&paid='.$user->uid.$this->fixed->id, $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertMatchesRegularExpression('/^[0-9A-Za-z]+$/', $query['paid']); // 使えるのは半角英数だけ

        $this->send($this->params($user, ['paid' => $query['paid']]))->assertOk();
        $this->assertSame($user->id, Conversion::sole()->user_id);
        $this->assertNull(Conversion::sole()->hold_reason);
    }

    public function test_pending_then_approved_confirms_price_times_rate_once(): void
    {
        $user = User::factory()->create();

        $this->send($this->params($user))->assertOk()->assertSee('OK');
        $conversion = Conversion::sole();
        $this->assertSame('afb', $conversion->provider);
        $this->assertSame(Conversion::STATUS_PENDING, $conversion->status);
        $this->assertSame(600, $conversion->points);
        $this->assertSame('100', $conversion->external_campaign_id);
        $this->assertSame($user->uid, $conversion->external_user_id);
        $this->assertSame(PointTransaction::STATUS_PENDING, $conversion->pointTransaction->status);

        // 再送は別の IP から同じ内容で届く
        $approved = $this->params($user, ['judge' => '1', 'time' => '2026-12-25 09:00:00']);
        $this->send($approved)->assertOk();
        $this->send($approved, '203.0.113.101')->assertOk();

        $conversion->refresh();
        $this->assertSame(Conversion::STATUS_APPROVED, $conversion->status);
        $this->assertSame('2026-12-23 10:00:00', $conversion->cv_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-25 09:00:00', $conversion->authenticated_at->format('Y-m-d H:i:s'));
        $this->assertSame(PointTransaction::STATUS_CONFIRMED, PointTransaction::sole()->status);
        $this->assertSame(['pending', 'granted', 'duplicate'], PostbackLog::orderBy('id')->pluck('result')->all());
        $this->assertSame(['afb-001'], PostbackLog::distinct()->pluck('cv_id')->all());
    }

    public function test_rejected_and_late_approval_is_recorded_as_conflict(): void
    {
        $user = User::factory()->create();
        $this->send($this->params($user))->assertOk();
        $this->send($this->params($user, ['judge' => '9', 'judgetime' => '2026-12-24 08:00:00']))->assertOk();
        $this->assertSame(PointTransaction::STATUS_REJECTED, PointTransaction::sole()->status);
        $this->assertSame('2026-12-24 08:00:00', Conversion::sole()->authenticated_at->format('Y-m-d H:i:s'));

        $this->send($this->params($user, ['judge' => '1']))->assertOk();
        $this->assertSame(Conversion::STATUS_REJECTED, Conversion::sole()->status);
        $this->assertSame(Conversion::STATUS_APPROVED, Conversion::sole()->conflict_status);
        $this->assertSame(PointTransaction::STATUS_REJECTED, PointTransaction::sole()->status);
    }

    public function test_missing_or_malformed_params_get_400(): void
    {
        $user = User::factory()->create();
        $bad = [['judge' => '2'], ['judge' => ''], ['price' => 'abc'], ['u' => ''], ['paid' => ''], ['adid' => ''], ['amount' => 'x']];

        foreach ($bad as $overrides) {
            $this->send($this->params($user, $overrides))->assertStatus(400);
        }

        $this->assertSame(0, Conversion::count());
        $this->assertSame(count($bad), PostbackLog::where('result', 'invalid_params')->where('provider', 'afb')->count());
        Mail::assertQueued(AdminAlert::class);
    }

    public function test_notice_without_readable_time_uses_the_received_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 23:55:02', 'Asia/Tokyo'));
        $user = User::factory()->create();

        // クエリで _received_at を送られても使わない
        $params = $this->params($user, ['u' => 'none', '_received_at' => '2020-01-01 00:00:00']);
        unset($params['time']);
        $this->send($params)->assertOk();
        $this->send($this->params($user, ['u' => 'bad', 'time' => 'not a date']))->assertOk();

        foreach (['none', 'bad'] as $u) {
            $this->assertSame('2026-12-23 23:55:02', Conversion::firstWhere('cv_id', $u)->cv_at->setTimezone('Asia/Tokyo')->format('Y-m-d H:i:s'));
        }
    }

    public function test_token_and_ip_are_separate_from_adtrack(): void
    {
        $params = $this->params(User::factory()->create());

        // AD.TRACK の秘密の文字列・送信元 IP では届かない
        $this->send($params, path: '/postback/test-path-token/afb')->assertNotFound();
        $this->send($params, '203.0.113.7')->assertNotFound();

        // 秘密の文字列が未設定なら受け付けない
        config(['poifo.postback.sources.afb.path_token' => '']);
        $this->send($params)->assertNotFound();
        $this->assertSame(0, Conversion::count());
    }

    public function test_tampered_or_unknown_campaign_is_held(): void
    {
        $user = User::factory()->create();

        // paid の案件IDを別の案件に書き換えても、afb が入れる adid と合わない
        $this->send($this->params($user, ['u' => 'a', 'paid' => $user->uid.$this->rate->id]))->assertOk();
        $this->send($this->params($user, ['u' => 'b', 'paid' => $user->uid.'99999']))->assertOk();
        // 他の ASP の案件
        $other = $this->campaign(['provider' => 'adtrack', 'external_id' => '100', 'revenue_type' => 'fixed_amount', 'reward' => '1000']);
        $this->send($this->params($user, ['u' => 'c', 'paid' => $user->uid.$other->id]))->assertOk();

        $this->assertSame(['unknown_campaign'], Conversion::distinct()->pluck('hold_reason')->all());
        $this->assertSame(3, Conversion::count());
    }

    public function test_amounts_are_checked(): void
    {
        $user = User::factory()->create();
        $this->send($this->params($user, ['u' => 'fixed', 'price' => '1200', 'judge' => '1']))->assertOk();
        // 購入額 10,000円 × 5% = 500円まで
        $this->send($this->params($user, ['u' => 'ok', 'price' => '500', 'amount' => '10000'], $this->rate))->assertOk();
        $this->send($this->params($user, ['u' => 'over', 'price' => '501', 'amount' => '10000'], $this->rate))->assertOk();
        config(['poifo.afb.max_points_per_conversion' => 500]);
        $this->send($this->params($user, ['u' => 'cap']))->assertOk();

        $holds = Conversion::pluck('hold_reason', 'cv_id')->all();
        $this->assertSame(['fixed' => 'amount_mismatch', 'ok' => null, 'over' => 'amount_over_limit', 'cap' => 'amount_over_cap'], $holds);
        // 保留は承認が来ても確定しない
        $this->assertSame(0, PointTransaction::where('status', PointTransaction::STATUS_CONFIRMED)->count());
        $this->assertSame(300, Conversion::firstWhere('cv_id', 'ok')->points);
    }

    public function test_unknown_member_is_held_and_can_be_assigned(): void
    {
        $this->send($this->params(User::factory()->make(['uid' => str_repeat('0', 26)])))->assertOk();
        $conversion = Conversion::sole();
        $this->assertSame('unknown_user', $conversion->hold_reason);

        $member = User::factory()->create();
        $this->assertTrue(app(ConversionLedger::class)->assignMemberAndRelease($conversion->id, $member)['released']);
        $this->assertSame($member->id, $conversion->fresh()->user_id);
    }

    public function test_paid_in_another_form_is_held_as_unknown_member(): void
    {
        $this->send($this->params(User::factory()->create(), ['paid' => 'test']))->assertOk();
        $this->assertSame('unknown_user', Conversion::sole()->hold_reason);
        $this->assertSame('test', Conversion::sole()->external_user_id);
    }

    public function test_withdrawn_member_gets_no_points(): void
    {
        $this->send($this->params(User::factory()->withdrawn()->create()))->assertOk();
        $this->assertSame(0, PointTransaction::count());
        $this->assertSame('withdrawn_user', PostbackLog::sole()->result);
    }

    public function test_failed_postback_can_be_reprocessed_from_admin(): void
    {
        $user = User::factory()->create();
        $log = PostbackLog::create(['provider' => 'afb', 'method' => 'GET', 'params' => $this->params($user), 'cv_id' => 'afb-001', 'result' => 'error']);
        $this->assertCount(1, PostbackLog::unresolvedErrors());

        $this->actingAs(Admin::factory()->create(), 'admin')->asAdminHost()->post("/postbacks/{$log->id}/reprocess")->assertRedirect();

        $this->assertSame('afb', Conversion::sole()->provider);
        $this->assertCount(0, PostbackLog::unresolvedErrors());
    }

    public function test_error_already_reflected_by_a_resend_is_resolved(): void
    {
        $user = User::factory()->create();
        PostbackLog::create(['provider' => 'afb', 'method' => 'GET', 'params' => $this->params($user), 'cv_id' => 'afb-001', 'result' => 'error']);
        $this->send($this->params($user), '203.0.113.101')->assertOk();

        $this->assertCount(0, PostbackLog::unresolvedErrors());
    }
}
