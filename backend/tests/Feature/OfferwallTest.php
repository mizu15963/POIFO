<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\CampaignController;
use App\Models\Campaign;
use App\Models\Conversion;
use App\Models\User;
use App\Services\GfRewards\PostbackHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * オファーウォールと入口ごとのインセンティブ率（機能仕様 4.8）
 */
class OfferwallTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/postback/test-path-token/gf-rewards';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['poifo.gf_rewards.offerwall_content_id' => 'ow-content-1']);

        // 案件一覧の率（60%）で取り込んだ案件。定額 300 ポイントの成果地点 gfr100、定率・上限 600 の成果地点 gfr200。
        // オファーウォール（80%）ではそれぞれ 400 ポイント・上限 800 になる
        Campaign::create([
            'external_id' => 'gfr1',
            'name' => 'テスト案件',
            'click_url' => 'https://example.com/click',
            'conversion_actions' => [
                ['conversion_action_id' => 'gfr100', 'incentive' => ['amount' => 300]],
                ['conversion_action_id' => 'gfr200', 'incentive' => ['rate' => 0.5, 'amount' => null], 'incentive_cost_limit' => 600],
            ],
        ]);
    }

    public function test_offerwall_redirects_members_with_user_id_digest_and_entry(): void
    {
        $user = User::factory()->create();

        $expected = 'https://ow-gf-rewards.com/ow-content-1?'.http_build_query([
            'userId' => $user->uid,
            'digest' => hash('sha256', $user->uid.';ow-content-1;test'),
            'media_session_1' => 'ow',
        ]);

        $this->actingAs($user)->asApiHost()->get('/go/offerwall')->assertRedirect($expected);
        $this->assertSame($expected, CampaignController::offerwallUrl($user->uid, 'ow-content-1', 'test'));
    }

    public function test_offerwall_sends_guests_to_front_login(): void
    {
        $this->asApiHost()->get('/go/offerwall')->assertRedirect('https://poifo.test/login/');
    }

    public function test_offerwall_sends_members_without_email_to_registration(): void
    {
        $user = User::factory()->withoutEmail()->create();

        $this->actingAs($user)->asApiHost()->get('/go/offerwall')
            ->assertRedirect('https://poifo.test/welcome/?'.http_build_query(['back' => '/']));
    }

    public function test_offerwall_is_closed_to_suspended_members(): void
    {
        $user = User::factory()->create(['status' => User::STATUS_SUSPENDED]);

        $this->actingAs($user)->asApiHost()->get('/go/offerwall')->assertForbidden();
    }

    public function test_offerwall_is_not_found_until_the_content_id_is_set(): void
    {
        config(['poifo.gf_rewards.offerwall_content_id' => '']);

        $this->actingAs(User::factory()->create())->asApiHost()->get('/go/offerwall')->assertNotFound();
    }

    public function test_offerwall_is_not_reachable_from_admin_host(): void
    {
        $this->actingAs(User::factory()->create())->asAdminHost()->get('/go/offerwall')->assertNotFound();
    }

    private function params(User $user, array $overrides = []): array
    {
        $params = array_merge([
            'user_id' => $user->uid,
            'cv_id' => 'cv-ow-1',
            'cv_action_id' => 'gfr100',
            'cv_action_name' => 'アプリインストール',
            'campaign_id' => 'gfr1',
            'campaign_name' => 'テスト案件',
            'cv_datetime' => '2026-11-29T10:00:00+09:00',
            'cv_status' => 0,
            'incentive_amount' => 400,
            'media_session_1' => 'ow',
        ], $overrides);
        $params['hash'] = PostbackHandler::hash('test', $params);

        return $params;
    }

    private function send(array $params)
    {
        return $this->asApiHost()->withHeader('x-poifo-viewer-ip', '192.0.2.10')
            ->get(self::PATH.'?'.http_build_query($params));
    }

    public function test_offerwall_conversion_is_granted_at_its_own_rate(): void
    {
        $user = User::factory()->create();

        // 案件一覧の率では 300P の成果地点が、オファーウォールの率では 300 × 80 ÷ 60 = 400P で届く
        $this->send($this->params($user))->assertOk()->assertContent('0');
        $this->send($this->params($user, ['cv_status' => 1]))->assertOk()->assertContent('1');

        $conversion = Conversion::sole();
        $this->assertSame('ow', $conversion->entry);
        $this->assertNull($conversion->hold_reason);
        $this->assertSame(400, $conversion->expected_points);
        $this->assertDatabaseHas('point_transactions', ['user_id' => $user->id, 'status' => 'confirmed', 'points' => 400]);
    }

    public function test_offerwall_amount_within_one_point_matches_and_beyond_is_held(): void
    {
        $user = User::factory()->create();

        foreach ([399 => 'cv-399', 401 => 'cv-401', 402 => 'cv-402', 398 => 'cv-398', 300 => 'cv-300'] as $amount => $cvId) {
            $this->send($this->params($user, ['cv_id' => $cvId, 'incentive_amount' => $amount]))->assertOk();
        }

        $this->assertSame(
            ['cv-399' => null, 'cv-401' => null, 'cv-402' => 'amount_mismatch', 'cv-398' => 'amount_mismatch', 'cv-300' => 'amount_mismatch'],
            Conversion::orderBy('id')->pluck('hold_reason', 'cv_id')->all(),
        );
    }

    public function test_offerwall_rate_based_action_is_checked_against_the_converted_limit(): void
    {
        $user = User::factory()->create();

        $this->send($this->params($user, ['cv_id' => 'cv-800', 'cv_action_id' => 'gfr200', 'incentive_amount' => 800]))->assertOk();
        $this->send($this->params($user, ['cv_id' => 'cv-801', 'cv_action_id' => 'gfr200', 'incentive_amount' => 801]))->assertOk();

        $this->assertSame(
            ['cv-800' => null, 'cv-801' => 'amount_over_limit'],
            Conversion::orderBy('id')->pluck('hold_reason', 'cv_id')->all(),
        );
    }

    public function test_rates_come_from_config(): void
    {
        config(['poifo.gf_rewards.incentive_rate_list' => 50, 'poifo.gf_rewards.incentive_rate_offerwall' => 100]);
        $user = User::factory()->create();

        $this->send($this->params($user, ['incentive_amount' => 600, 'cv_status' => 1]))->assertOk()->assertContent('1');

        $this->assertSame(600, Conversion::sole()->expected_points);
    }

    public function test_offerwall_conversion_of_a_campaign_not_in_the_list_is_held(): void
    {
        $user = User::factory()->create();

        // 同じ案件が両方の入口に載るので、取り込んでいない案件は入口に関係なく保留
        $this->send($this->params($user, ['cv_id' => 'cv-a', 'campaign_id' => 'gfr-unknown', 'cv_status' => 1]))->assertOk()->assertContent('0');
        $this->send($this->params($user, ['cv_id' => 'cv-b', 'cv_action_id' => 'gfr999', 'cv_status' => 1]))->assertOk()->assertContent('0');

        $this->assertSame(['unknown_campaign', 'unknown_action'], Conversion::orderBy('id')->pluck('hold_reason')->all());
    }

    public function test_offerwall_conversion_of_unknown_user_is_still_held(): void
    {
        $this->send($this->params(User::factory()->make(['uid' => '01UNKNOWNUSER0000000000000'])))->assertOk()->assertContent('0');

        $this->assertSame('unknown_user', Conversion::sole()->hold_reason);
    }

    public function test_list_entry_and_missing_entry_are_checked_without_the_ratio(): void
    {
        $user = User::factory()->create();

        // オファーウォールの率の 400P は、案件一覧（または入口が分からない）なら 300P と食い違うので保留
        $this->send($this->params($user, ['cv_id' => 'cv-list', 'media_session_1' => 'list']))->assertOk();
        $this->send($this->params($user, ['cv_id' => 'cv-none', 'media_session_1' => null]))->assertOk();
        $this->send($this->params($user, ['cv_id' => 'cv-other', 'media_session_1' => 'something']))->assertOk();
        $this->send($this->params($user, ['cv_id' => 'cv-list-ok', 'media_session_1' => 'list', 'incentive_amount' => 300]))->assertOk();

        $this->assertSame(
            ['amount_mismatch', 'amount_mismatch', 'amount_mismatch', null],
            Conversion::orderBy('id')->pluck('hold_reason')->all(),
        );
        $this->assertSame(['list', 'list', 'list', 'list'], Conversion::orderBy('id')->pluck('entry')->all());
    }

    public function test_entry_is_kept_from_the_first_notification(): void
    {
        $user = User::factory()->create();

        $this->send($this->params($user))->assertOk();
        // 承認の通知で media_session_1 が欠けても、最初の入口（オファーウォール）で判定する
        $this->send($this->params($user, ['cv_status' => 1, 'media_session_1' => null]))->assertOk()->assertContent('1');

        $this->assertSame('ow', Conversion::sole()->entry);
        $this->assertNull(Conversion::sole()->hold_reason);
    }
}
