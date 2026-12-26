<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Campaign;
use App\Models\Conversion;
use App\Models\Event;
use App\Models\EventParticipant;
use App\Models\MemberNotice;
use App\Models\PointTransaction;
use App\Models\ReferralRank;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\Events\EventParticipationService;
use App\Services\GfRewards\PostbackHandler;
use App\Services\Points\PointExpiry;
use App\Services\Referrals\ReferralService;
use App\Services\Withdrawals\WithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

// 個別のお知らせ（docs/specs/functional-spec.md 11.1.1）
class MemberNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Campaign::create([
            'external_id' => 'gfr1',
            'name' => 'テスト案件',
            'click_url' => 'https://example.com/click',
            'conversion_actions' => [['conversion_action_id' => 'gfr100', 'incentive' => ['amount' => null], 'incentive_cost_limit' => 100000]],
        ]);
    }

    private function notice(User $user, string $title = 'ご連絡'): MemberNotice
    {
        return MemberNotice::create(['user_id' => $user->id, 'kind' => MemberNotice::KIND_MESSAGE, 'title' => $title, 'body' => '本文']);
    }

    private function postback(User $user, int $points, int $status, string $cvId, string $campaign = 'gfr1'): void
    {
        app(PostbackHandler::class)->handle([
            'user_id' => $user->uid, 'cv_id' => $cvId, 'cv_action_id' => 'gfr100', 'cv_action_name' => '会員登録', 'campaign_id' => $campaign,
            'campaign_name' => 'テスト案件', 'cv_datetime' => '2026-11-20T10:00:00+09:00', 'cv_status' => $status, 'incentive_amount' => $points,
        ]);
    }

    /** @return list<string> 届いた順のタイトル */
    private function titles(User $user, ?string $kind = null): array
    {
        return MemberNotice::where('user_id', $user->id)->when($kind, fn ($q) => $q->where('kind', $kind))->orderBy('id')->pluck('title')->all();
    }

    public function test_member_sees_only_own_notices(): void
    {
        [$me, $other] = User::factory()->count(2)->create();
        $mine = $this->notice($me, '自分宛て');
        $theirs = $this->notice($other, '他人宛て');

        $this->asApiHost()->getJson('/v1/me/notices')->assertUnauthorized();

        $this->actingAs($me, 'web')->asApiHost();
        $this->getJson('/v1/me/notices')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', '自分宛て')->assertJsonPath('data.0.is_unread', true)->assertJsonMissingPath('data.0.body');
        $this->getJson("/v1/me/notices/{$mine->id}")->assertOk()->assertJsonPath('data.body', '本文');
        $this->getJson("/v1/me/notices/{$theirs->id}")->assertNotFound();
        // 全員向けのお知らせには混ざらない
        $this->getJson('/v1/news')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_seen_marks_only_own_notices_up_to_the_given_id(): void
    {
        [$me, $other] = User::factory()->count(2)->create();
        $this->notice($other);
        $seen = $this->notice($me);
        $later = $this->notice($me, '一覧を開いた後に届いた');

        $this->actingAs($me, 'web')->asApiHost();
        $this->getJson('/v1/me')->assertJsonPath('data.unread_notice_count', 2)->assertJsonPath('data.unread_news_count', 0);
        $this->postJson('/v1/me/notices/seen', ['up_to_id' => $seen->id])->assertOk()->assertJsonPath('data.unread_notice_count', 1);

        $this->assertNull($later->fresh()->read_at);
        $this->assertSame(1, $other->unreadNoticeCount());
        $this->postJson('/v1/me/notices/seen')->assertUnprocessable();
    }

    public function test_admin_sends_to_selected_members_and_can_take_it_back(): void
    {
        $admin = Admin::factory()->create();
        [$a, $b, $c] = User::factory()->count(3)->create();
        $this->actingAs($admin, 'admin')->asAdminHost();

        $this->get('/member-notices/create?uid='.$a->uid)->assertOk()->assertSee($a->uid);
        $this->post('/member-notices', ['uids' => "{$a->uid}\n{$b->uid}\n{$a->uid}", 'title' => '確認のお願い', 'body' => '本文です'])
            ->assertRedirect('/member-notices');

        $this->assertSame(['確認のお願い'], $this->titles($a));
        $this->assertSame(['確認のお願い'], $this->titles($b));
        $this->assertSame([], $this->titles($c));
        $this->assertSame(2, AdminAuditLog::where('action', 'member_notice.send')->count());

        $this->get('/member-notices?uid='.$a->uid)->assertOk()->assertSee('確認のお願い')->assertDontSee($b->uid);
        $this->get('/members/'.$a->id)->assertOk()->assertSee('確認のお願い');

        $this->delete('/member-notices/'.MemberNotice::firstWhere('user_id', $a->id)->id)->assertSessionHasNoErrors();
        $this->assertSame([], $this->titles($a));
        $this->assertSame(1, AdminAuditLog::where('action', 'member_notice.delete')->count());
    }

    public function test_nothing_is_sent_when_any_recipient_is_unknown_or_withdrawn(): void
    {
        $user = User::factory()->create();
        $withdrawn = User::factory()->withdrawn()->create();
        $this->actingAs(Admin::factory()->create(), 'admin')->asAdminHost();

        foreach (['01unknown', $withdrawn->uid] as $bad) {
            $this->post('/member-notices', ['uids' => "{$user->uid}\n{$bad}", 'title' => 'x', 'body' => 'y'])->assertSessionHasErrors('uids');
        }
        $this->post('/member-notices', ['uids' => ' , ', 'title' => 'x', 'body' => 'y'])->assertSessionHasErrors('uids');
        $this->assertSame(0, MemberNotice::count());
    }

    public function test_admin_screen_is_not_open_to_guests_or_on_the_api_host(): void
    {
        $this->asAdminHost()->get('/member-notices')->assertRedirect('/login');
        $this->actingAs(Admin::factory()->create(), 'admin')->asApiHost()->get('/member-notices')->assertNotFound();
    }

    public function test_point_adjustment_notifies_unless_unchecked(): void
    {
        $user = User::factory()->create();
        $this->actingAs(Admin::factory()->create(), 'admin')->asAdminHost();
        $url = "/members/{$user->id}/points";

        $this->post($url, ['points' => 1500, 'reason' => 'お詫び', 'notify' => '1'])->assertSessionHasNoErrors();
        $this->post($url, ['points' => -500, 'reason' => '訂正'])->assertSessionHasNoErrors();
        $this->post($url, ['points' => 10, 'reason' => 'テスト', 'notify' => '0'])->assertSessionHasNoErrors();
        // 調整できなかったときは送らない
        $this->post($url, ['points' => -99999, 'reason' => '訂正', 'notify' => '1'])->assertSessionHasErrors();

        $this->assertSame(['1,500Pを付与しました', 'ポイントを調整しました（-500P）'], $this->titles($user));
        $this->assertStringContainsString('理由：お詫び', MemberNotice::first()->body);

        // 自動のお知らせは取り消せない
        $this->delete('/member-notices/'.MemberNotice::first()->id)->assertSessionHasErrors('notice');
        $this->assertSame(2, MemberNotice::count());
    }

    public function test_conversion_notifies_once_per_status_even_without_email(): void
    {
        $user = User::factory()->withoutEmail()->create();

        $this->postback($user, 300, 0, 'cv-1');
        $this->postback($user, 300, 0, 'cv-1');
        $this->postback($user, 300, 1, 'cv-1');
        $this->postback($user, 300, 1, 'cv-1');
        $this->postback($user, 0, 2, 'cv-2');

        $this->assertSame(['ポイントが判定中になりました', 'ポイントが確定しました', 'ポイントが否認されました'], $this->titles($user));
        $this->assertStringContainsString("案件：テスト案件\n成果地点：会員登録\nポイント：300P", MemberNotice::first()->body);
        $this->assertStringNotContainsString('0P', MemberNotice::latest('id')->first()->body);
    }

    public function test_held_conversion_notifies_when_released(): void
    {
        $user = User::factory()->create();
        $this->postback($user, 300, 1, 'held', 'unknown-campaign');
        $this->assertSame([], $this->titles($user));

        app(PostbackHandler::class)->releaseHold(Conversion::firstWhere('cv_id', 'held')->id);
        $this->assertSame(['ポイントが確定しました'], $this->titles($user));
    }

    public function test_referral_reward_initial_bonus_and_rank_up(): void
    {
        ReferralSetting::current()->update(['initial_threshold_points' => 1000, 'initial_bonus_points' => 100]);
        $next = ReferralRank::where('code', '!=', ReferralRank::PARTNER)->orderBy('min_valid_referrals')->skip(1)->first();
        $next->update(['min_valid_referrals' => 1]);
        $referrer = User::factory()->create();
        $friend = User::factory()->create(['referred_by_user_id' => $referrer->id, 'display_name' => '秘密の友達']);

        // 判定中・否認では送らない
        $this->postback($friend, 1000, 0, 'cv-1');
        $this->postback($friend, 1000, 0, 'cv-2');
        $this->postback($friend, 1000, 2, 'cv-2');
        $this->assertSame([], $this->titles($referrer));

        $this->postback($friend, 1000, 1, 'cv-1');
        $this->assertSame([
            '友達紹介の紹介報酬 50Pを付与しました',
            '友達紹介の初回特典 100Pを付与しました',
            "紹介ランクが「{$next->name}」になりました",
        ], $this->titles($referrer));

        // 同じランクのままなら、ランクのお知らせは増えない
        $this->postback($friend, 1000, 1, 'cv-3');
        $this->assertCount(1, $this->titles($referrer, MemberNotice::KIND_RANK_UP));

        // 友達の名前・案件は書かない
        foreach (MemberNotice::where('user_id', $referrer->id)->get() as $n) {
            $this->assertStringNotContainsString('秘密の友達', $n->title.$n->body);
            $this->assertStringNotContainsString('テスト案件', $n->title.$n->body);
        }
    }

    public function test_becoming_partner_notifies_only_the_first_time(): void
    {
        $user = User::factory()->create();
        $service = app(ReferralService::class);
        $service->setPartnerRate($user, '12');
        $service->setPartnerRate($user, '15');
        $service->setPartnerRate($user, null);

        $this->assertCount(1, $this->titles($user, MemberNotice::KIND_RANK_UP));
        $this->assertStringContainsString('12%', MemberNotice::first()->body);
    }

    public function test_event_reward_expiry_and_rejected_withdrawal(): void
    {
        $admin = Admin::factory()->create();
        $user = User::factory()->create();

        $event = Event::create(['title' => 'もくもく会', 'starts_at' => now()->subHour(), 'ends_at' => now(), 'status' => 'published', 'reward_points' => 50]);
        $participant = EventParticipant::create([
            'event_id' => $event->id, 'user_id' => $user->id, 'attendance_code' => 'ABCD', 'status' => EventParticipant::STATUS_JOINED,
            'joined_at' => now(), EventParticipant::presenceColumn('start') => now(), EventParticipant::presenceColumn('end') => now(),
        ]);
        $this->assertTrue(app(EventParticipationService::class)->check($participant, $admin, true));

        $withdrawal = WithdrawalRequest::create([
            'user_id' => $user->id, 'exchange_method' => 'dg_bank', 'points' => 1000, 'yen_per_point' => 1, 'amount_yen' => 1000, 'fee_yen' => 0,
            'status' => WithdrawalRequest::STATUS_REQUESTED, 'recipient_snapshot' => [], 'reviewable_after' => now(),
        ]);
        app(WithdrawalService::class)->reject($withdrawal, $admin, '運営内のメモ');
        $this->assertStringNotContainsString('運営内のメモ', MemberNotice::latest('id')->first()->body);

        $this->assertSame(1, app(PointExpiry::class)->expireDue(now()->addDays(PointExpiry::VALID_DAYS + 2)));

        $this->assertSame([
            'イベントの参加ポイント 50Pを付与しました',
            'ポイント交換を取り消し、1,000Pをお返ししました',
            '有効期限が切れたポイントがあります（1,050P）',
        ], $this->titles($user));
        $this->assertSame(0, (int) PointTransaction::where('user_id', $user->id)->sum('points'));
    }
}
