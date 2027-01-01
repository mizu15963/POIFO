<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Campaign;
use App\Models\User;
use App\Services\Campaigns\ManualCampaigns;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** 管理画面で登録する案件（AD.TRACK・自社。機能仕様 4.9・5.4）と /go/ のパラメータ */
class ManualCampaignTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    private const HEADER = "ポイフォ案件ID,ASP,広告ID,計測リンク,案件名,説明,成果条件,カテゴリ,対象端末,アイコンURL,報酬の種類,報酬額,掲載状態,掲載開始,掲載終了\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = Admin::factory()->create();
        config(['poifo.providers.adtrack.incentive_rate' => 60]);
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin, 'admin')->asAdminHost();
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'provider' => 'adtrack', 'external_id' => 'art1', 'click_url' => 'https://ad-track.example/ad/p/r?_site=1&_article=art1',
            'name' => '動画アプリ 無料登録', 'description' => '説明', 'conversion_condition' => '初回登録', 'category' => '無料会員登録',
            'platform' => '', 'icon_url' => '', 'revenue_type' => 'fixed_amount', 'reward' => '1500', 'external_status' => 'started',
            'starts_at' => '', 'ends_at' => '',
        ], $overrides);
    }

    private function upload(string $csv): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('campaigns.csv', $csv);
    }

    public function test_admin_registers_a_campaign_and_points_are_calculated(): void
    {
        $this->admin()->post('/campaigns', $this->form())->assertRedirect();

        $c = Campaign::sole();
        $this->assertSame('adtrack', $c->provider);
        $this->assertSame('1500.00', (string) $c->reward_amount);
        $this->assertSame(900, $c->max_points);
        $this->assertSame('started', $c->external_status);
        // カテゴリは外部キーでつなぎ、ASP のカテゴリ名の列は使わない（機能仕様 4.7）
        $this->assertSame('無料会員登録', $c->campaignCategory->name);
        $this->assertNull($c->category);
        $this->assertSame(900, $c->conversion_actions[0]['incentive']['amount']);
        $this->assertFalse($c->is_hidden);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'campaign.create', 'target_id' => $c->id]);

        // 会員サイトには計算後のポイントだけが出て、「最大」は付かない
        $this->asApiHost()->getJson("/v1/campaigns/{$c->id}")
            ->assertOk()
            ->assertJsonPath('data.points', 900)
            ->assertJsonPath('data.points_is_max', false)
            ->assertJsonPath('data.points_rate', null)
            ->assertJsonPath('data.category', '無料会員登録')
            ->assertJsonMissingPath('data.reward_amount');
    }

    public function test_rate_campaign_shows_member_rate(): void
    {
        $this->admin()->post('/campaigns', $this->form(['revenue_type' => 'fixed_rate', 'reward' => '5.5']))->assertRedirect();

        $c = Campaign::sole();
        $this->assertNull($c->max_points);
        $this->assertSame('5.50', (string) $c->reward_rate);
        // 5.5% × 60% = 3.3%
        $this->asApiHost()->getJson('/v1/campaigns')->assertOk()
            ->assertJsonPath('data.0.points', null)
            ->assertJsonPath('data.0.points_rate', 3.3);
    }

    public function test_validation_errors(): void
    {
        $this->admin()->from('/campaigns/create')->post('/campaigns', $this->form(['external_id' => '', 'category' => '存在しない', 'reward' => '1,000']))
            ->assertRedirect('/campaigns/create')->assertSessionHasErrors();
        $this->admin()->post('/campaigns', $this->form(['revenue_type' => 'fixed_rate', 'reward' => '120']))->assertSessionHasErrors();
        $this->admin()->post('/campaigns', $this->form(['provider' => 'gf_rewards']))->assertSessionHasErrors();
        $this->assertSame(0, Campaign::count());

        // 同じ ASP で同じ広告ID は登録できない。自社案件は広告ID なしでよい
        $this->admin()->post('/campaigns', $this->form())->assertSessionHasNoErrors();
        $this->admin()->post('/campaigns', $this->form())->assertSessionHasErrors();
        $this->admin()->post('/campaigns', $this->form(['provider' => 'own', 'external_id' => '', 'reward' => '300']))->assertSessionHasNoErrors();
        $this->admin()->post('/campaigns', $this->form(['provider' => 'own', 'external_id' => '', 'reward' => '300']))->assertSessionHasNoErrors();
        // 自社案件は率 100%（報酬額＝ポイント）
        $this->assertSame([300, 300], Campaign::where('provider', 'own')->pluck('max_points')->all());
    }

    public function test_edit_changes_content_but_not_display_settings_or_provider(): void
    {
        $c = app(ManualCampaigns::class)->save(null, ManualCampaigns::validate($this->form())[0]);
        $c->update(['is_featured' => true, 'sort_order' => 5, 'is_hidden' => true]);

        $this->admin()->get("/campaigns/{$c->id}/edit")->assertOk()->assertSee('動画アプリ 無料登録');
        $this->admin()->put("/campaigns/{$c->id}/content", $this->form(['provider' => 'own', 'name' => '新しい名前', 'reward' => '2000', 'external_status' => 'paused']))
            ->assertRedirect();

        $c->refresh();
        $this->assertSame('adtrack', $c->provider);
        $this->assertSame('新しい名前', $c->name);
        $this->assertSame(1200, $c->max_points);
        $this->assertSame('paused', $c->external_status);
        $this->assertTrue($c->is_featured);
        $this->assertTrue($c->is_hidden);
        $this->assertSame(5, $c->sort_order);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'campaign.update_content', 'target_id' => $c->id]);
    }

    public function test_gf_campaigns_cannot_be_edited_and_pages_need_admin_host(): void
    {
        $gf = Campaign::create(['external_id' => 'gfr1', 'name' => 'GF', 'click_url' => 'https://example.com/']);

        $this->admin()->get("/campaigns/{$gf->id}/edit")->assertNotFound();
        $this->admin()->put("/campaigns/{$gf->id}/content", $this->form())->assertNotFound();
        $this->actingAs($this->admin, 'admin')->asApiHost()->get('/campaigns/create')->assertNotFound();
    }

    public function test_paused_campaign_is_not_listed(): void
    {
        app(ManualCampaigns::class)->save(null, ManualCampaigns::validate($this->form(['external_status' => 'paused']))[0]);

        $this->asApiHost()->getJson('/v1/campaigns')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_csv_import_previews_then_creates_and_updates(): void
    {
        $existing = app(ManualCampaigns::class)->save(null, ManualCampaigns::validate($this->form(['external_id' => 'art1']))[0]);
        $existing->update(['is_featured' => true]);
        $own = app(ManualCampaigns::class)->save(null, ManualCampaigns::validate($this->form(['provider' => 'own', 'external_id' => '', 'reward' => '100']))[0]);

        // BOM 付き、列の順番は自由（ポイフォ案件ID の列を後ろにしても読む）
        $csv = "\xEF\xBB\xBF".self::HEADER
            .",adtrack,art1,https://ad-track.example/a,名前を変更,,,無料会員登録,,,定額,2000,掲載中,,\n"
            .",AD.TRACK,art2,https://ad-track.example/b,新しい案件,説明,条件,アプリインストール,ios,https://img.example/a.png,定率,4,停止,2026-12-20,2027-01-31 23:59\n"
            ."{$own->id},own,,https://poifo.example/x,自社案件の変更,,,無料会員登録,,,定額,150,掲載中,,\n"
            ."\n";

        $this->admin()->post('/campaigns/import', ['file' => $this->upload($csv)])->assertRedirect('/campaigns/import');
        $this->admin()->get('/campaigns/import')->assertOk()->assertSee('新規 1件・更新 2件・エラー 0件')->assertSee('反映する');
        // 確認の段階では変わらない
        $this->assertSame(2, Campaign::count());

        $this->admin()->post('/campaigns/import/apply')->assertRedirect('/campaigns');

        $this->assertSame(3, Campaign::count());
        $existing->refresh();
        $this->assertSame('名前を変更', $existing->name);
        $this->assertSame(1200, $existing->max_points);
        $this->assertTrue($existing->is_featured);
        $new = Campaign::firstWhere('external_id', 'art2');
        $this->assertSame('fixed_rate', $new->revenue_type);
        $this->assertSame('paused', $new->external_status);
        $this->assertSame('ios', $new->platform);
        $this->assertSame('2027-01-31 23:59', $new->ends_at->format('Y-m-d H:i'));
        $this->assertSame(150, $own->fresh()->max_points);
        $log = AdminAuditLog::firstWhere('action', 'campaign.import');
        $this->assertSame(['create' => 1, 'update' => 2], array_intersect_key($log->payload, ['create' => 0, 'update' => 0]));
    }

    public function test_csv_with_any_error_is_not_applied(): void
    {
        $gf = Campaign::create(['external_id' => 'gfr1', 'name' => 'GF', 'click_url' => 'https://example.com/']);
        $csv = self::HEADER
            .",adtrack,art1,https://ad-track.example/a,正しい行,,,無料会員登録,,,定額,1000,掲載中,,\n"
            .",adtrack,,https://ad-track.example/b,広告IDなし,,,無料会員登録,,,定額,1000,掲載中,,\n"
            .",adtrack,art1,https://ad-track.example/a,同じ広告ID,,,無料会員登録,,,定額,1000,掲載中,,\n"
            ."{$gf->id},adtrack,gfr1,https://example.com/,GFの案件,,,無料会員登録,,,定額,1000,掲載中,,\n"
            .",adtrack,art9,https://ad-track.example/a,知らない値,,,ないカテゴリ,,,時価,1000,公開,,\n";

        $this->admin()->post('/campaigns/import', ['file' => $this->upload($csv)]);
        $this->admin()->get('/campaigns/import')->assertOk()
            ->assertSee('新規 1件・更新 0件・エラー 4件')
            ->assertSee('同じ案件が 2 行目にもあります')
            ->assertSee('管理画面では編集できない案件です')
            ->assertDontSee('反映する</button>', false);

        $this->admin()->post('/campaigns/import/apply')->assertRedirect('/campaigns/import')->assertSessionHasErrors();
        $this->assertSame(1, Campaign::count());
    }

    public function test_csv_with_wrong_header_or_encoding_is_rejected(): void
    {
        $this->admin()->post('/campaigns/import', ['file' => $this->upload("名前,報酬\na,1\n")]);
        $this->admin()->get('/campaigns/import')->assertSee('見出しが足りません');

        $this->admin()->post('/campaigns/import', ['file' => $this->upload(mb_convert_encoding(self::HEADER, 'SJIS-win', 'UTF-8'))]);
        $this->admin()->get('/campaigns/import')->assertSee('UTF-8 ではありません');
        $this->assertSame(0, Campaign::count());
    }

    public function test_export_writes_the_import_format(): void
    {
        $c = app(ManualCampaigns::class)->save(null, ManualCampaigns::validate($this->form(['reward' => '1500.5']))[0]);
        Campaign::create(['external_id' => 'gfr1', 'name' => 'GF', 'click_url' => 'https://example.com/']);

        $csv = $this->admin()->get('/campaigns/export')->assertOk()->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF".str_replace('報酬額,', '報酬額,インセンティブ率,', trim(self::HEADER)).',自動付与', $csv);
        $this->assertStringContainsString("{$c->id},adtrack,art1,", $csv);
        $this->assertStringContainsString(',定額,1500.5,,掲載中,', $csv);
        $this->assertStringNotContainsString('gfr1', $csv);

        // 書き出したものをそのまま取り込むと、全部「更新」になる
        $this->admin()->post('/campaigns/import', ['file' => $this->upload(substr($csv, 3))]);
        $this->admin()->get('/campaigns/import')->assertSee('新規 0件・更新 1件・エラー 0件');
    }

    public function test_go_adds_suid_and_sad_for_adtrack_and_nothing_for_own(): void
    {
        $user = User::factory()->create();
        $adtrack = app(ManualCampaigns::class)->save(null, ManualCampaigns::validate($this->form())[0]);
        $own = app(ManualCampaigns::class)->save(null, ManualCampaigns::validate($this->form(['provider' => 'own', 'external_id' => '', 'click_url' => 'https://poifo.example/lp']))[0]);

        $this->actingAs($user)->asApiHost()->get("/go/{$adtrack->id}")
            ->assertRedirect('https://ad-track.example/ad/p/r?_site=1&_article=art1&'.http_build_query(['suid' => $user->uid, 'sad' => (string) $adtrack->id]));
        $this->actingAs($user)->asApiHost()->get("/go/{$own->id}")->assertRedirect('https://poifo.example/lp');
        $this->assertDatabaseCount('campaign_clicks', 2);
    }

    public function test_recalculate_points_after_rate_change(): void
    {
        $c = app(ManualCampaigns::class)->save(null, ManualCampaigns::validate($this->form())[0]);
        $this->assertSame(900, $c->max_points);

        config(['poifo.providers.adtrack.incentive_rate' => 70]);
        $this->artisan('campaigns:recalculate-points')->assertSuccessful();

        $this->assertSame(1050, $c->fresh()->max_points);
        $this->assertSame(1050, $c->fresh()->conversion_actions[0]['incentive']['amount']);
    }

    public function test_rate_can_be_set_per_campaign(): void
    {
        // 案件ごとの率 70% → 1,500円 × 70% = 1,050P。空なら ASP 共通の 60%
        $this->admin()->post('/campaigns', $this->form(['incentive_rate' => '70']))->assertSessionHasNoErrors();
        $this->admin()->post('/campaigns', $this->form(['external_id' => 'art2', 'incentive_rate' => '']))->assertSessionHasNoErrors();
        $this->admin()->post('/campaigns', $this->form(['external_id' => 'art3', 'revenue_type' => 'fixed_rate', 'reward' => '5', 'incentive_rate' => '80']))->assertSessionHasNoErrors();
        $this->admin()->post('/campaigns', $this->form(['external_id' => 'art4', 'incentive_rate' => '101']))->assertSessionHasErrors();
        $this->admin()->post('/campaigns', $this->form(['external_id' => 'art4', 'incentive_rate' => '7割']))->assertSessionHasErrors();

        $this->assertSame('70.00', (string) Campaign::firstWhere('external_id', 'art1')->incentive_rate);
        $this->assertSame(1050, Campaign::firstWhere('external_id', 'art1')->max_points);
        $this->assertNull(Campaign::firstWhere('external_id', 'art2')->incentive_rate);
        $this->assertSame(900, Campaign::firstWhere('external_id', 'art2')->max_points);
        // 5% × 80% = 4%
        $this->assertSame(4, Campaign::firstWhere('external_id', 'art3')->conversion_actions[0]['incentive']['rate']);

        // ASP 共通の率を変えて計算し直しても、案件ごとの率の案件は変わらない
        config(['poifo.providers.adtrack.incentive_rate' => 50]);
        $this->artisan('campaigns:recalculate-points')->assertSuccessful();
        $this->assertSame(1050, Campaign::firstWhere('external_id', 'art1')->max_points);
        $this->assertSame(750, Campaign::firstWhere('external_id', 'art2')->max_points);
    }

    public function test_csv_sets_rate_and_old_csv_keeps_it(): void
    {
        $header = str_replace('報酬額,', '報酬額,インセンティブ率,', self::HEADER);
        $this->admin()->post('/campaigns/import', ['file' => $this->upload($header
            .",adtrack,art1,https://ad-track.example/a,率あり,,,無料会員登録,,,定額,1000,75,掲載中,,\n"
            .",adtrack,art2,https://ad-track.example/b,率なし,,,無料会員登録,,,定額,1000,,掲載中,,\n"
            .",adtrack,art3,https://ad-track.example/c,率が変,,,無料会員登録,,,定額,1000,abc,掲載中,,\n")]);
        $this->admin()->get('/campaigns/import')->assertSee('エラー 1件');

        $this->admin()->post('/campaigns/import', ['file' => $this->upload($header
            .",adtrack,art1,https://ad-track.example/a,率あり,,,無料会員登録,,,定額,1000,75,掲載中,,\n"
            .",adtrack,art2,https://ad-track.example/b,率なし,,,無料会員登録,,,定額,1000,,掲載中,,\n")]);
        $this->admin()->post('/campaigns/import/apply')->assertRedirect('/campaigns');
        $this->assertSame(750, Campaign::firstWhere('external_id', 'art1')->max_points);
        $this->assertSame(600, Campaign::firstWhere('external_id', 'art2')->max_points);

        // インセンティブ率の列がない前の形の CSV で更新しても、案件ごとの率は残る
        $this->admin()->post('/campaigns/import', ['file' => $this->upload(self::HEADER
            .",adtrack,art1,https://ad-track.example/a,名前だけ変更,,,無料会員登録,,,定額,2000,掲載中,,\n")]);
        $this->admin()->post('/campaigns/import/apply')->assertRedirect('/campaigns');
        $c = Campaign::firstWhere('external_id', 'art1');
        $this->assertSame('名前だけ変更', $c->name);
        $this->assertSame('75.00', (string) $c->incentive_rate);
        $this->assertSame(1500, $c->max_points);

        // 前の見出し「会員への率」の CSV も読める（2026-12-20 に「インセンティブ率」へ改名）
        $this->admin()->post('/campaigns/import', ['file' => $this->upload(str_replace('報酬額,', '報酬額,会員への率,', self::HEADER)
            .",adtrack,art1,https://ad-track.example/a,前の見出し,,,無料会員登録,,,定額,1000,50,掲載中,,\n")]);
        $this->admin()->post('/campaigns/import/apply')->assertRedirect('/campaigns');
        $this->assertSame('50.00', (string) Campaign::firstWhere('external_id', 'art1')->incentive_rate);
    }

    public function test_gf_campaign_sync_is_no_longer_scheduled(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command)->implode("\n");

        $this->assertStringNotContainsString('gf:sync-campaigns', $commands);
    }
}
