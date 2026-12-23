<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Campaign;
use App\Models\CampaignCategory;
use App\Models\User;
use App\Services\Release\ReleaseReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// 公開前の DB リセット（docs/server/README.md）
class ReleaseResetTest extends TestCase
{
    use RefreshDatabase;

    private User $friend;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = Admin::factory()->create();
        $category = CampaignCategory::firstOrCreate(['name' => 'テスト用カテゴリ']);
        $campaign = Campaign::create([
            'provider' => 'adtrack', 'external_id' => '1', 'name' => 'テスト案件', 'category_id' => $category->id,
            'click_url' => 'https://example.com/', 'external_status' => 'started',
        ]);

        // 自分のテーブルを参照する行（紹介した会員・再処理した受信ログ）と、外部キーでつながる行を入れておく
        $referrer = User::factory()->create();
        $this->friend = User::factory()->create();
        $this->friend->forceFill(['referred_by_user_id' => $referrer->id])->save();

        DB::table('favorites')->insert(['user_id' => $this->friend->id, 'campaign_id' => $campaign->id]);
        DB::table('campaign_clicks')->insert(['user_id' => $this->friend->id, 'campaign_id' => $campaign->id]);
        $log = DB::table('postback_logs')->insertGetId(['method' => 'GET', 'params' => '{}', 'result' => 'granted']);
        DB::table('postback_logs')->insert(['method' => 'GET', 'params' => '{}', 'result' => 'error', 'reprocess_log_id' => $log]);
        $conversion = DB::table('conversions')->insertGetId([
            'cv_id' => 'cv-1', 'user_id' => $this->friend->id, 'external_user_id' => $this->friend->uid, 'status' => 'approved',
            'points' => 100, 'last_payload' => '{}',
        ]);
        DB::table('point_transactions')->insert([
            'user_id' => $this->friend->id, 'type' => 'conversion', 'status' => 'confirmed', 'points' => 100,
            'conversion_id' => $conversion, 'admin_id' => $admin->id,
        ]);
    }

    public function test_every_table_is_either_deleted_or_kept(): void
    {
        $this->assertSame([], app(ReleaseReset::class)->unknownTables());
        $this->assertSame([], array_intersect(ReleaseReset::DELETE, ReleaseReset::KEEP));
    }

    public function test_without_execute_it_only_shows_counts(): void
    {
        config(['poifo.release_reset_enabled' => true]);

        $this->artisan('release:reset-data')->expectsOutputToContain('DRY RUN')->assertSuccessful();

        $this->assertModelExists($this->friend);
    }

    public function test_it_stops_when_disabled_or_not_confirmed(): void
    {
        $this->artisan('release:reset-data --execute')->expectsOutputToContain('POIFO_RELEASE_RESET_ENABLED')->assertFailed();

        config(['poifo.release_reset_enabled' => true]);
        $this->artisan('release:reset-data --execute')->expectsQuestion('Type RESET to delete', 'yes')->assertFailed();

        $this->assertModelExists($this->friend);
        $this->assertSame(1, Campaign::count());
    }

    public function test_it_stops_when_an_unknown_table_exists(): void
    {
        config(['poifo.release_reset_enabled' => true]);
        Schema::create('something_new', fn ($table) => $table->id());

        $this->artisan('release:reset-data --execute')->expectsOutputToContain('something_new')->assertFailed();

        $this->assertModelExists($this->friend);
    }

    public function test_it_deletes_test_data_and_keeps_admins_and_settings(): void
    {
        config(['poifo.release_reset_enabled' => true]);
        $kept = app(ReleaseReset::class)->counts(ReleaseReset::KEEP);
        $this->assertGreaterThan(0, $kept['admins']);
        $this->assertGreaterThan(0, $kept['campaign_categories']);
        $this->assertGreaterThan(0, $kept['referral_ranks']);

        $this->artisan('release:reset-data --execute')->expectsQuestion('Type RESET to delete', 'RESET')
            ->expectsOutputToContain('DONE')->assertSuccessful();

        $left = array_filter(app(ReleaseReset::class)->counts(ReleaseReset::DELETE));
        $this->assertSame(['admin_audit_logs' => 1], $left);
        $this->assertSame('release.reset_by_cli', AdminAuditLog::sole()->action);
        $this->assertSame($kept, app(ReleaseReset::class)->counts(ReleaseReset::KEEP));
    }
}
