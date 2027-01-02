<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Campaign;
use App\Models\CampaignClick;
use App\Models\CampaignInvite;
use App\Models\User;
use App\Services\Campaigns\CampaignInvites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 招待URL限定の案件（機能仕様 4.11） */
class CampaignInviteTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function campaign(array $overrides = []): Campaign
    {
        return Campaign::create(array_merge([
            'provider' => 'own', 'external_id' => 'c'.++$this->seq, 'name' => '限定の案件', 'click_url' => 'https://ads.example/x',
            'external_status' => 'started', 'max_points' => 100, 'is_invite_only' => true, 'is_featured' => true,
        ], $overrides))->refresh();
    }

    private function invite(Campaign $campaign): CampaignInvite
    {
        return app(CampaignInvites::class)->issue($campaign, null, null);
    }

    public function test_invite_only_campaign_never_appears_without_the_url(): void
    {
        $c = $this->campaign();
        $c->syncTags(['game']);
        $this->invite($c);
        $member = User::factory()->create();

        foreach ([null, $member] as $user) {
            $user && $this->actingAs($user);
            foreach (['', '?featured=1', '?tag=game', '?sort=points'] as $query) {
                $this->asApiHost()->getJson('/v1/campaigns'.$query)->assertOk()->assertJsonCount(0, 'data');
            }
            $this->asApiHost()->getJson('/v1/campaign-categories')->assertJsonCount(0, 'data');
            $this->asApiHost()->getJson("/v1/campaigns/{$c->id}")->assertNotFound();
        }
        $this->get("/go/{$c->id}")->assertNotFound();
        $this->putJson("/v1/me/favorites/{$c->id}")->assertNotFound();
        $this->assertSame(0, CampaignClick::count());
    }

    public function test_invite_url_opens_only_its_own_campaign(): void
    {
        $c = $this->campaign();
        $other = $this->campaign();
        $token = $this->invite($c)->token;

        $this->asApiHost()->getJson("/v1/campaigns/{$c->id}?invite={$token}")->assertOk()->assertJsonPath('data.is_invite_only', true);
        $this->asApiHost()->getJson("/v1/campaigns/{$other->id}?invite={$token}")->assertNotFound();
        foreach (['invite=wrong', 'invite=', 'invite[]='.$token, 'invite=%25'] as $bad) {
            $this->asApiHost()->getJson("/v1/campaigns/{$c->id}?{$bad}")->assertNotFound();
        }

        $this->actingAs(User::factory()->create());
        $this->asApiHost()->get("/go/{$other->id}?invite={$token}")->assertNotFound();
        $this->asApiHost()->get("/go/{$c->id}?invite={$token}")->assertRedirect('https://ads.example/x');
        $this->assertSame($c->id, CampaignClick::sole()->campaign_id);
    }

    public function test_url_stops_working_when_revoked_or_campaign_is_not_available(): void
    {
        $c = $this->campaign();
        $first = $this->invite($c);
        $second = $this->invite($c);
        app(CampaignInvites::class)->revoke($first);

        $this->asApiHost()->getJson("/v1/campaigns/{$c->id}?invite={$first->token}")->assertNotFound();
        $this->asApiHost()->getJson("/v1/campaigns/{$c->id}?invite={$second->token}")->assertOk();

        foreach ([['is_hidden' => true], ['is_hidden' => false, 'external_status' => 'paused'], ['external_status' => 'started', 'ends_at' => now()->subMinute()]] as $state) {
            $c->update($state);
            $this->asApiHost()->getJson("/v1/campaigns/{$c->id}?invite={$second->token}")->assertNotFound();
        }
    }

    public function test_normal_campaign_ignores_the_invite_parameter(): void
    {
        $c = $this->campaign(['is_invite_only' => false]);
        $this->asApiHost()->getJson("/v1/campaigns/{$c->id}?invite=anything")->assertOk()->assertJsonPath('data.is_invite_only', false);
    }

    public function test_member_without_email_returns_to_the_invite_url_after_welcome(): void
    {
        $c = $this->campaign();
        $token = $this->invite($c)->token;

        $location = $this->actingAs(User::factory()->withoutEmail()->create())->asApiHost()
            ->get("/go/{$c->id}?invite={$token}")->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame("/campaigns/detail/?id={$c->id}&invite={$token}", $query['back']);
    }

    public function test_click_history_tells_invite_only_from_ended(): void
    {
        $user = User::factory()->create();
        $campaigns = [
            $this->campaign(['is_invite_only' => false]),
            $this->campaign(),
            $this->campaign(['external_status' => 'paused']),
        ];
        foreach ($campaigns as $c) {
            CampaignClick::create(['user_id' => $user->id, 'campaign_id' => $c->id]);
        }

        $rows = collect($this->actingAs($user)->asApiHost()->getJson('/v1/me/clicks')->assertOk()->json('data'))->keyBy('campaign_id');
        $this->assertSame([[true, false], [false, true], [false, false]], array_map(fn ($c) => [$rows[$c->id]['listed'], $rows[$c->id]['invite_only']], $campaigns));
    }

    public function test_admin_registers_issues_and_revokes(): void
    {
        $this->actingAs(Admin::factory()->create(), 'admin')->asAdminHost();
        $this->post('/campaigns', [
            'provider' => 'own', 'click_url' => 'https://ads.example/x', 'name' => '限定の案件', 'category' => '無料会員登録',
            'revenue_type' => 'fixed_amount', 'reward' => '50', 'external_status' => 'started', 'is_invite_only' => '1',
        ])->assertSessionHasNoErrors();
        $c = Campaign::sole();
        $this->assertTrue($c->is_invite_only);

        $this->post("/campaigns/{$c->id}/invites", ['label' => 'Aさん'])->assertSessionHasNoErrors()->assertRedirect("/campaigns/{$c->id}/invites");
        $invite = CampaignInvite::sole();
        $this->assertSame("https://poifo.test/campaigns/detail/?id={$c->id}&invite={$invite->token}", str_replace(config('poifo.front_url'), 'https://poifo.test', $invite->url()));
        $this->get("/campaigns/{$c->id}/invites")->assertOk()->assertSee($invite->url())->assertSee('Aさん');
        $this->get('/campaigns?filter=invite_only')->assertOk()->assertSee("/campaigns/{$c->id}/invites");

        // 別の案件の URL からは止められない
        $other = $this->campaign();
        $this->post("/campaigns/{$other->id}/invites/{$invite->id}/revoke")->assertNotFound();
        $this->post("/campaigns/{$c->id}/invites/{$invite->id}/revoke")->assertRedirect();
        $this->assertNotNull($invite->refresh()->revoked_at);
        $this->get("/campaigns/{$c->id}/invites")->assertDontSee($invite->token);
        $this->assertSame(['campaign.create', 'campaign.invite_issue', 'campaign.invite_revoke'], AdminAuditLog::orderBy('id')->pluck('action')->all());

        // 一覧で限定を外すとふつうの案件に戻り、発行はできない
        $this->put("/campaigns/{$c->id}", ['sort_order' => 0])->assertSessionHasNoErrors();
        $this->assertFalse($c->refresh()->is_invite_only);
        $this->post("/campaigns/{$c->id}/invites")->assertSessionHasErrors('label');
        $this->assertSame(1, CampaignInvite::count());
    }

    public function test_invite_pages_are_not_served_to_guests_or_on_the_api_host(): void
    {
        $c = $this->campaign();
        $this->asAdminHost()->get("/campaigns/{$c->id}/invites")->assertRedirect('/login');
        $this->asApiHost()->get("/campaigns/{$c->id}/invites")->assertNotFound();
    }
}
