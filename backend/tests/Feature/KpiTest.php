<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Campaign;
use App\Models\User;
use App\Services\Kpi\KpiReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// KPI（docs/specs/functional-spec.md 9.3、画面 A19）と、会員がサイトを使った日の記録
class KpiTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_member_activity_is_recorded_once_a_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-18 09:00', 'Asia/Tokyo'));
        $user = User::factory()->create();

        $this->actingAs($user)->asApiHost()->getJson('/v1/me')->assertOk();
        $this->actingAs($user->fresh())->asApiHost()->getJson('/v1/me')->assertOk();

        $this->assertSame(1, DB::table('user_active_days')->count());
        $this->assertSame('2026-12-18', $user->fresh()->last_active_on->toDateString());

        $this->travelTo(CarbonImmutable::parse('2026-12-19 00:05', 'Asia/Tokyo'));
        $this->actingAs($user->fresh())->asApiHost()->getJson('/v1/me')->assertOk();

        $this->assertSame(['2026-12-18', '2026-12-19'], DB::table('user_active_days')->orderBy('active_on')->pluck('active_on')
            ->map(fn ($d) => substr((string) $d, 0, 10))->all());
    }

    public function test_guests_are_not_recorded(): void
    {
        $this->asApiHost()->getJson('/v1/campaigns')->assertOk();
        $this->assertSame(0, DB::table('user_active_days')->count());
    }

    public function test_kpi_page_is_admin_only_and_not_on_the_api_host(): void
    {
        $this->asAdminHost()->get('/kpi')->assertRedirect();
        $this->actingAs(Admin::factory()->create(), 'admin')->asApiHost()->get('/kpi')->assertNotFound();
    }

    public function test_kpi_counts_by_day_and_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00', 'Asia/Tokyo'));
        $campaign = Campaign::create([
            'external_id' => 'gfr1', 'name' => 'テスト案件', 'click_url' => 'https://measurement.example.com/click/abc',
            'external_status' => 'started', 'max_points' => 500,
        ]);

        $a = User::factory()->create(['created_at' => '2026-12-01 10:00']);
        $b = User::factory()->create(['created_at' => '2026-12-01 23:30', 'referred_by_user_id' => $a->id]);
        User::factory()->create(['created_at' => '2026-11-15 10:00']);
        User::factory()->withdrawn()->create(['created_at' => '2026-11-10 10:00', 'withdrawn_at' => '2026-12-05 10:00']);
        // デバッグ用の会員は数えない
        $debug = User::factory()->create(['line_user_id' => 'debug:tester', 'created_at' => '2026-12-01 11:00']);

        foreach ([$a, $a, $b, $debug] as $u) {
            DB::table('campaign_clicks')->insert(['user_id' => $u->id, 'campaign_id' => $campaign->id, 'created_at' => '2026-12-02 10:00']);
        }
        DB::table('user_active_days')->insert([
            ['active_on' => '2026-12-02', 'user_id' => $a->id],
            ['active_on' => '2026-12-03', 'user_id' => $a->id],
            ['active_on' => '2026-12-03', 'user_id' => $b->id],
            ['active_on' => '2026-12-03', 'user_id' => $debug->id],
        ]);

        $conv = fn (string $cv, ?int $userId, string $status, ?string $authAt, ?string $netCost) => DB::table('conversions')->insertGetId([
            'provider' => 'gf_rewards', 'cv_id' => $cv, 'user_id' => $userId, 'external_user_id' => 'x', 'status' => $status,
            'points' => 300, 'net_cost' => $netCost, 'authenticated_at' => $authAt, 'last_payload' => '{}',
            'created_at' => '2026-12-02 12:00', 'updated_at' => '2026-12-02 12:00',
        ]);
        $c1 = $conv('cv1', $a->id, 'approved', '2026-12-10 09:00', '500.40');
        $conv('cv2', $b->id, 'rejected', '2026-12-10 09:00', '500.00');
        $conv('cv3', $debug->id, 'approved', '2026-12-10 09:00', '9999.00');

        DB::table('point_transactions')->insert([
            ['user_id' => $a->id, 'type' => 'conversion', 'status' => 'confirmed', 'points' => 300, 'conversion_id' => $c1, 'confirmed_at' => '2026-12-10 09:00', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $a->id, 'type' => 'adjustment', 'status' => 'confirmed', 'points' => 50, 'conversion_id' => null, 'confirmed_at' => '2026-12-10 10:00', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $a->id, 'type' => 'adjustment', 'status' => 'confirmed', 'points' => -20, 'conversion_id' => null, 'confirmed_at' => '2026-12-10 11:00', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $a->id, 'type' => 'withdrawal', 'status' => 'confirmed', 'points' => -100, 'conversion_id' => null, 'confirmed_at' => '2026-12-11 09:00', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('withdrawal_requests')->insert([
            ['user_id' => $a->id, 'exchange_method' => 'bank_transfer', 'points' => 1000, 'amount_yen' => 1000, 'status' => 'requested', 'created_at' => '2026-12-11 09:00', 'updated_at' => now()],
            ['user_id' => $b->id, 'exchange_method' => 'bank_transfer', 'points' => 2000, 'amount_yen' => 2000, 'status' => 'rejected', 'created_at' => '2026-12-11 09:00', 'updated_at' => now()],
        ]);

        $report = app(KpiReport::class);
        $daily = $report->daily(CarbonImmutable::parse('2026-12-01'));

        $this->assertCount(31, $daily);
        $this->assertSame(2, $daily['2026-12-01']['signups']);
        $this->assertSame(1, $daily['2026-12-01']['referred_signups']);
        $this->assertSame(3, $daily['2026-12-02']['clicks']);
        $this->assertSame(2, $daily['2026-12-02']['clickers']);
        $this->assertSame(2, $daily['2026-12-03']['active_users']);
        $this->assertSame(2, $daily['2026-12-02']['conversions']);
        $this->assertSame(1, $daily['2026-12-10']['approved']);
        $this->assertSame(1, $daily['2026-12-10']['rejected']);
        $this->assertSame(500, $daily['2026-12-10']['revenue']);
        $this->assertSame(300, $daily['2026-12-10']['points_earned']);
        // 管理画面からの付与はプラスの調整だけ
        $this->assertSame(50, $daily['2026-12-10']['points_admin']);
        $this->assertSame(150, $daily['2026-12-10']['gross_profit']);
        $this->assertSame(1, $daily['2026-12-11']['withdrawals']);
        $this->assertSame(1000, $daily['2026-12-11']['withdrawal_yen']);

        $monthly = $report->monthly(CarbonImmutable::parse('2026-12-01'), 2);
        $this->assertSame(['2026-12', '2026-11'], array_keys($monthly));
        $this->assertSame(2, $monthly['2026-12']['active_users']);
        $this->assertSame(2, $monthly['2026-12']['clickers']);
        // 12月末: a・b・11月登録の1人（退会した人は除く）。11月末は退会前なので2人
        $this->assertSame(3, $monthly['2026-12']['members_end']);
        $this->assertSame(2, $monthly['2026-11']['members_end']);
        $this->assertSame(2, $monthly['2026-12']['cohort_clicked']);
        $this->assertSame(1, $monthly['2026-12']['cohort_converted']);

        $this->actingAs(Admin::factory()->create(), 'admin')->asAdminHost()
            ->get('/kpi?month=2026-12')->assertOk()->assertSee('KPI')->assertSee('2026年12月');

        $csv = $this->actingAs(Admin::factory()->create(), 'admin')->asAdminHost()
            ->get('/kpi/export?month=2026-12&type=monthly')->assertOk()->streamedContent();
        $this->assertStringContainsString('月末の会員数', $csv);
        $this->assertStringContainsString('2026-12,2,1,2,', $csv);
    }
}
