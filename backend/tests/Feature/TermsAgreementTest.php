<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 初回登録（S27）での利用規約への同意（機能仕様 3.5） */
class TermsAgreementTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_without_agreement_is_sent_to_welcome_and_can_agree(): void
    {
        $user = User::factory()->withoutTermsAgreement()->create();
        $campaign = Campaign::create([
            'external_id' => 'gfr1', 'name' => 'テスト案件', 'click_url' => 'https://measurement.example.com/click/abc',
            'external_status' => 'started', 'max_points' => 500,
        ]);

        $this->actingAs($user)->asApiHost()->getJson('/v1/me')->assertOk()->assertJsonPath('data.terms_agreed', false);
        $this->actingAs($user)->asApiHost()->get('/go/'.$campaign->id)
            ->assertRedirect('https://poifo.test/welcome/?back=%2Fcampaigns%2Fdetail%2F%3Fid%3D'.$campaign->id);

        $this->actingAs($user)->asApiHost()->postJson('/v1/me/terms', ['agree' => false])
            ->assertUnprocessable()->assertJsonValidationErrors(['agree']);

        $this->actingAs($user)->asApiHost()->postJson('/v1/me/terms', ['agree' => true])
            ->assertOk()->assertJsonPath('data.terms_version', '1.0');

        $fresh = $user->fresh();
        $this->assertNotNull($fresh->terms_agreed_at);
        $this->assertFalse($fresh->needsWelcome());
        $this->actingAs($fresh)->asApiHost()->getJson('/v1/me')->assertJsonPath('data.terms_agreed', true);
        $this->actingAs($fresh)->asApiHost()->get('/go/'.$campaign->id)
            ->assertRedirect('https://measurement.example.com/click/abc?user_id='.$user->uid.'&media_session_1=list');
    }

    public function test_raising_version_asks_again(): void
    {
        $user = User::factory()->create();
        $this->assertFalse($user->needsWelcome());

        config(['poifo.terms_version' => '1.1']);

        $this->assertTrue($user->fresh()->needsWelcome());
        $this->actingAs($user)->asApiHost()->getJson('/v1/me')->assertJsonPath('data.terms_agreed', false);
    }

    public function test_requires_login(): void
    {
        $this->asApiHost()->postJson('/v1/me/terms', ['agree' => true])->assertUnauthorized();
    }
}
