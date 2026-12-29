<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Campaign;
use App\Models\EmailVerification;
use App\Models\MemberNotice;
use App\Models\PointTransaction;
use App\Models\User;
use App\Services\Campaigns\ManualCampaigns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** メール登録の自社案件（機能仕様 4.10）。掲載中の間だけ、はじめての確認でポイントが付く */
class OwnCampaignRewardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'provider' => 'own', 'external_id' => null, 'click_url' => 'https://poifo.test/mypage/account/', 'name' => 'メールアドレスの登録',
            'category' => '無料会員登録', 'revenue_type' => 'fixed_amount', 'reward' => '50', 'auto_reward' => 'email_verification',
            'external_status' => 'started',
        ], $overrides);
    }

    private function campaign(array $overrides = []): Campaign
    {
        [$data, $errors] = ManualCampaigns::validate($this->form($overrides));
        $this->assertSame([], $errors);

        return app(ManualCampaigns::class)->save(null, $data);
    }

    /** 確認メールのリンクを開く */
    private function verify(User $user, string $email = 'a@example.com')
    {
        $token = 'token-'.$user->id.'-'.$email;
        EmailVerification::create(['user_id' => $user->id, 'email' => $email, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);

        return $this->asApiHost()->postJson('/v1/email/verify', ['token' => $token])->assertOk();
    }

    public function test_first_verification_awards_points_while_listed(): void
    {
        $this->campaign();
        $user = User::factory()->withoutEmail()->create();

        $this->verify($user)->assertJsonPath('data.points_awarded', 50);

        $t = PointTransaction::sole();
        $this->assertSame([$user->id, 'own_campaign', 'confirmed', 50, 'メールアドレスの登録'], [$t->user_id, $t->type, $t->status, $t->points, $t->description]);
        $this->assertNotNull($user->refresh()->last_point_earned_at);
        $this->assertSame('campaign_reward', MemberNotice::sole()->kind);

        // アドレスを変えて確認し直しても、もう付かない
        $this->verify($user, 'b@example.com')->assertJsonPath('data.points_awarded', 0);
        $this->assertSame('b@example.com', $user->refresh()->email);
        $this->assertSame(1, PointTransaction::count());
    }

    public function test_no_points_unless_listed_but_email_is_still_verified(): void
    {
        $campaign = $this->campaign(['external_status' => 'paused']);
        $states = [
            [],
            ['external_status' => 'started', 'is_hidden' => true],
            ['is_hidden' => false, 'starts_at' => now()->addDay()],
            ['starts_at' => null, 'ends_at' => now()->subDay()],
        ];
        foreach ($states as $i => $state) {
            $campaign->update($state);
            $user = User::factory()->withoutEmail()->create();
            $this->verify($user, "m{$i}@example.com")->assertJsonPath('data.points_awarded', 0);
            $this->assertTrue($user->refresh()->hasVerifiedEmail());
        }
        $this->assertSame(0, PointTransaction::count());

        // 掲載を再開すると、それからの確認には付く
        $campaign->update(['ends_at' => null]);
        $this->verify(User::factory()->withoutEmail()->create())->assertJsonPath('data.points_awarded', 50);
    }

    public function test_already_verified_member_gets_nothing_and_does_not_see_it(): void
    {
        $campaign = $this->campaign();
        $member = User::factory()->create();

        $this->asApiHost()->getJson('/v1/campaigns')->assertJsonCount(1, 'data');
        $this->asApiHost()->getJson("/v1/campaigns/{$campaign->id}")
            ->assertJsonPath('data.auto_reward', 'email_verification')->assertJsonPath('data.is_completed', false);

        $this->actingAs($member)->asApiHost()->getJson('/v1/campaigns')->assertJsonCount(0, 'data');
        $this->asApiHost()->getJson('/v1/campaign-categories')->assertJsonCount(0, 'data');
        $this->asApiHost()->getJson("/v1/campaigns/{$campaign->id}")->assertOk()->assertJsonPath('data.is_completed', true);

        $this->verify($member, 'new@example.com')->assertJsonPath('data.points_awarded', 0);
        $this->assertSame(0, PointTransaction::count());
    }

    public function test_auto_reward_is_only_for_own_fixed_campaigns(): void
    {
        foreach ([['provider' => 'adtrack', 'external_id' => 'x'], ['revenue_type' => 'fixed_rate'], ['auto_reward' => 'unknown'], ['reward' => '0.5']] as $bad) {
            $this->assertNotSame([], ManualCampaigns::validate($this->form($bad))[1]);
        }
    }

    public function test_admin_form_and_csv_keep_the_setting(): void
    {
        $this->actingAs(Admin::factory()->create(), 'admin')->asAdminHost();
        $this->post('/campaigns', $this->form())->assertSessionHasNoErrors();
        $campaign = Campaign::sole();
        $this->assertSame('email_verification', $campaign->auto_reward);
        $this->get("/campaigns/{$campaign->id}/edit")->assertOk()->assertSee('自動付与');
        $this->get('/campaigns')->assertSee('自動付与: メールアドレスの確認');

        $csv = $this->get('/campaigns/export')->streamedContent();
        $this->assertStringContainsString('メールアドレスの確認', $csv);
        // 列のない前の形の CSV で更新しても、自動付与は外れない
        $old = "ポイフォ案件ID,ASP,広告ID,計測リンク,案件名,説明,成果条件,カテゴリ,対象端末,アイコンURL,報酬の種類,報酬額,掲載状態,掲載開始,掲載終了\n"
            ."{$campaign->id},自社,,https://poifo.test/mypage/account/,新しい名前,,,無料会員登録,,,定額,80,掲載中,,\n";
        foreach ([$csv, $old] as $content) {
            $this->post('/campaigns/import', ['file' => UploadedFile::fake()->createWithContent('c.csv', $content)]);
            $this->post('/campaigns/import/apply')->assertSessionHasNoErrors();
            $this->assertSame('email_verification', $campaign->refresh()->auto_reward);
        }
        $this->assertSame([80, '新しい名前'], [$campaign->max_points, $campaign->name]);
    }
}
