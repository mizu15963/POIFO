<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Campaign;
use App\Models\CampaignClick;
use App\Models\MaintenanceSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * メンテナンスの予定（機能仕様 9.5）: 管理画面での登録、/v1/maintenance、直前の案件の停止
 */
class MaintenanceScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function schedule(array $attrs = []): MaintenanceSchedule
    {
        return MaintenanceSchedule::create(array_merge([
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(5),
            'campaigns_stop_at' => now()->addHour(),
        ], $attrs));
    }

    private function campaign(): Campaign
    {
        return Campaign::create([
            'external_id' => 'gfr1', 'name' => 'テスト案件', 'click_url' => 'https://example.com/c', 'external_status' => 'started',
        ]);
    }

    public function test_api_returns_null_without_a_schedule_and_ignores_finished_ones(): void
    {
        $this->schedule(['starts_at' => now()->subHours(5), 'ends_at' => now()->subMinute(), 'campaigns_stop_at' => now()->subHours(6)]);

        $this->asApiHost()->getJson('/v1/maintenance')->assertOk()->assertJsonPath('data', null);
    }

    public function test_api_returns_the_current_schedule(): void
    {
        $s = $this->schedule();

        $this->asApiHost()->getJson('/v1/maintenance')->assertOk()
            ->assertJsonPath('data.starts_at', $s->starts_at->toIso8601String())
            ->assertJsonPath('data.ends_at', $s->ends_at->toIso8601String())
            ->assertJsonPath('data.campaigns_stop_at', $s->campaigns_stop_at->toIso8601String())
            ->assertJsonPath('data.campaigns_stopped', false);

        $this->travel(61)->minutes();
        $this->asApiHost()->getJson('/v1/maintenance')->assertJsonPath('data.campaigns_stopped', true);
    }

    public function test_api_stays_open_during_artisan_down(): void
    {
        $this->schedule();
        $this->artisan('down')->assertSuccessful();

        try {
            $this->asApiHost()->getJson('/v1/maintenance')->assertOk()->assertJsonPath('data.campaigns_stopped', false);
            $this->asApiHost()->getJson('/v1/campaigns')->assertStatus(503);
        } finally {
            $this->artisan('up');
        }
    }

    public function test_campaign_click_is_stopped_before_maintenance(): void
    {
        $user = User::factory()->create();
        $campaign = $this->campaign();
        $this->schedule(['campaigns_stop_at' => now()->subMinute()]);

        $this->actingAs($user)->asApiHost()->get('/go/'.$campaign->id)
            ->assertRedirect('https://poifo.test/campaigns/detail/?id='.$campaign->id);
        $this->assertSame(0, CampaignClick::count());
    }

    public function test_campaign_click_works_before_the_stop_time_and_after_the_end(): void
    {
        $user = User::factory()->create();
        $campaign = $this->campaign();
        $s = $this->schedule();

        $this->actingAs($user)->asApiHost()->get('/go/'.$campaign->id)->assertRedirectContains('https://example.com/c');

        $s->update(['starts_at' => now()->subHours(3), 'campaigns_stop_at' => now()->subHours(4), 'ends_at' => now()->subMinute()]);
        $this->actingAs($user)->asApiHost()->get('/go/'.$campaign->id)->assertRedirectContains('https://example.com/c');
        $this->assertSame(2, CampaignClick::count());
    }

    public function test_offerwall_is_stopped_before_maintenance(): void
    {
        config(['poifo.gf_rewards.offerwall_content_id' => 'ow-content-1']);
        $this->schedule(['campaigns_stop_at' => now()->subMinute()]);

        $this->actingAs(User::factory()->create())->asApiHost()->get('/go/offerwall')->assertRedirect('https://poifo.test/');
    }

    public function test_admin_registers_changes_and_cancels_the_schedule(): void
    {
        $admin = Admin::factory()->create();
        $as = fn () => $this->actingAs($admin, 'admin')->asAdminHost();

        $as()->get('/maintenance')->assertOk()->assertSee('予定を登録する');

        $as()->put('/maintenance', [
            'starts_at' => now()->addDay()->format('Y-m-d\T02:00'),
            'ends_at' => now()->addDay()->format('Y-m-d\T05:00'),
            'campaigns_stop_at' => now()->addDay()->format('Y-m-d\T01:30'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, MaintenanceSchedule::count());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'maintenance.create']);

        // 2回目の保存は同じ予定を変える（予定は1件だけ）
        $as()->put('/maintenance', [
            'starts_at' => now()->addDay()->format('Y-m-d\T03:00'),
            'ends_at' => now()->addDay()->format('Y-m-d\T06:00'),
            'campaigns_stop_at' => now()->addDay()->format('Y-m-d\T02:30'),
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, MaintenanceSchedule::count());
        $this->assertSame('03:00', MaintenanceSchedule::first()->starts_at->format('H:i'));
        $as()->get('/maintenance')->assertSee('予定を変更する');

        $as()->delete('/maintenance')->assertRedirect();
        $this->assertSame(0, MaintenanceSchedule::count());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'maintenance.delete']);
    }

    public function test_admin_validation(): void
    {
        $admin = Admin::factory()->create();

        $this->actingAs($admin, 'admin')->asAdminHost()->put('/maintenance', [
            'starts_at' => now()->addDay()->format('Y-m-d\T02:00'),
            'ends_at' => now()->addDay()->format('Y-m-d\T01:00'),
            'campaigns_stop_at' => now()->addDay()->format('Y-m-d\T03:00'),
        ])->assertSessionHasErrors(['ends_at', 'campaigns_stop_at']);
        $this->assertSame(0, MaintenanceSchedule::count());
    }

    public function test_admin_maintenance_is_not_on_the_api_host(): void
    {
        $this->actingAs(Admin::factory()->create(), 'admin')->asApiHost()->get('/maintenance')->assertNotFound();
    }
}
