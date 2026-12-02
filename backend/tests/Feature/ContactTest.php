<?php

namespace Tests\Feature;

use App\Mail\ContactCopyMail;
use App\Mail\ContactMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** お問い合わせフォーム（機能仕様 11.2） */
class ContactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['poifo.contact.to_address' => 'support@poifo.test']);
    }

    /** @return array<string, mixed> */
    private function input(array $override = []): array
    {
        return array_merge([
            'name' => '山田 太郎',
            'email' => 'taro@example.com',
            'category' => 'other',
            'body' => "ポイントがつきません。\n<確認> & お願いします",
            'confirm_help' => true,
            'agree' => true,
        ], $override);
    }

    private function send(array $override = [], string $ip = '203.0.113.5')
    {
        return $this->asApiHost()->withHeader('x-poifo-viewer-ip', $ip)->postJson('/v1/contact', $this->input($override));
    }

    public function test_guest_can_send_and_mail_goes_to_operator_with_reply_to_and_copy(): void
    {
        $this->send(['category' => 'account', 'symptom' => 'lost_line', 'name' => 'たろう'])->assertOk()->assertJsonPath('data.sent', true);

        Mail::assertSent(ContactMail::class, function (ContactMail $mail) {
            $mail->assertHasSubject('【ポイフォ】お問い合わせ（アカウント・ログインについて）');
            // テキストメールなので、入力された記号はエスケープせずにそのまま出す
            $mail->assertSeeInText('<確認> & お願いします');
            // 選択肢はコードではなく名前で載せる
            $mail->assertSeeInText('機種変更などで LINE を引き継げなかった');
            $mail->assertSeeInText('ログインせずに送信');

            return $mail->hasTo('support@poifo.test') && $mail->hasReplyTo('taro@example.com');
        });
        // 送った人への知らせは定型文だけ（入力した名前・本文・案件名は載せない。他人宛ての宣伝メールの中継に使われないように）
        Mail::assertQueued(ContactCopyMail::class, function (ContactCopyMail $mail) {
            $mail->assertSeeInText('お問い合わせを受け付けました');
            // 受付日時と種類（選択肢の名前）は載せる。署名は運営事務局
            $mail->assertSeeInText('アカウント・ログインについて');
            $mail->assertSeeInText('ポイフォ運営事務局');
            $mail->assertSeeInText('https://poifo.test/contact/');
            $mail->assertDontSeeInText('セキュリティのため');
            $mail->assertDontSeeInText('山田');
            $mail->assertDontSeeInText('ポイントがつきません');
            $mail->assertDontSeeInText('たろう');

            return $mail->hasTo('taro@example.com');
        });
    }

    public function test_logged_in_member_uid_and_category_fields_are_added(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->send([
            'category' => 'points', 'campaign' => 'テスト案件', 'used_on' => '2026-11-30', 'situation' => 'pending',
            // ほかの種類の項目は受け取らない
            'symptom' => 'other', 'friend_joined' => '無視される',
        ])->assertOk();

        Mail::assertSent(ContactMail::class, function (ContactMail $mail) use ($user) {
            $mail->assertSeeInText($user->uid);
            $mail->assertSeeInText('テスト案件');
            $mail->assertSeeInText('2026-11-30');
            $mail->assertSeeInText('判定中のまま変わらない');
            $mail->assertDontSeeInText('無視される');

            return true;
        });
    }

    public function test_points_exchange_and_referral_need_login(): void
    {
        foreach (['points', 'exchange', 'referral'] as $category) {
            $this->send(['category' => $category, 'campaign' => 'x', 'used_on' => '2026-11-30', 'situation' => 'pending', 'requested_on' => '2026-11-30'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['category']);
        }

        Mail::assertNothingSent();
    }

    public function test_category_fields_are_required_and_options_are_checked(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->send(['category' => 'points', 'situation' => 'unknown', 'used_on' => '2099-01-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['campaign', 'situation', 'used_on']);
        $this->send(['category' => 'privacy'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['request_type', 'is_member']);

        Mail::assertNothingSent();
    }

    public function test_validation_and_privacy_agreement(): void
    {
        $this->send(['agree' => false, 'confirm_help' => false, 'category' => 'unknown', 'body' => str_repeat('あ', 2001), 'name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['agree', 'confirm_help', 'category', 'body', 'name']);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_honeypot_pretends_success_without_sending(): void
    {
        $this->send(['website' => 'http://spam.example'])->assertOk()->assertJsonPath('data.sent', true);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_too_many_urls_are_rejected(): void
    {
        $this->send(['body' => 'https://a.example https://b.example http://c.example https://d.example'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['body']);

        Mail::assertNothingSent();
    }

    public function test_same_ip_can_send_five_times_an_hour(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->send()->assertOk();
        }
        $this->send()->assertUnprocessable()->assertJsonValidationErrors(['form']);
        // 別の IP からは送れる
        $this->send([], '203.0.113.6')->assertOk();

        Mail::assertSentCount(6);
    }

    public function test_not_accepted_without_destination_address(): void
    {
        config(['poifo.contact.to_address' => '']);

        $this->send()->assertUnprocessable()->assertJsonValidationErrors(['form']);
        Mail::assertNothingSent();
    }

    public function test_only_on_api_host(): void
    {
        $this->asAdminHost()->postJson('/v1/contact', $this->input())->assertNotFound();
    }
}
