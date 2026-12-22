<?php

namespace Tests\Feature;

use App\Jobs\IssueDigitalGift;
use App\Mail\AdminAlert;
use App\Mail\GiftIssuedMail;
use App\Models\Admin;
use App\Models\PointTransaction;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\DigitalGift\GiftIssuer;
use App\Services\Exchange\ExchangeMethod;
use App\Services\Withdrawals\WithdrawalException;
use App\Services\Withdrawals\WithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * デジタルギフトで発行する交換先（docs/specs/functional-spec.md 7.7）。
 */
class DigitalGiftExchangeTest extends TestCase
{
    use RefreshDatabase;

    private const PURCHASE = 'b55ed98db0389a6203386be31e6f06db64f17a80';

    private const GIFTS_URL = 'https://demo.digital-gift.jp/api/partner/purchases/'.self::PURCHASE.'/gifts';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'poifo.digital_gift.base_url' => 'https://demo.digital-gift.jp/api/partner',
            'poifo.digital_gift.access_key' => str_repeat('a', 40),
            'poifo.digital_gift.secret' => 'GEZDGNBVGY3TQOJQ',
            'poifo.exchange_methods.digital_gift.status' => 'open',
            'poifo.exchange_methods.digital_gift.purchase_id' => self::PURCHASE,
            'poifo.exchange_methods.digital_gift.denominations' => '1000-10000/500',
            'poifo.exchange_methods.digital_gift.logo' => '/images/exchange/digital-gift.png',
        ]);
    }

    private function member(int $points = 5000): User
    {
        $user = User::factory()->create();
        PointTransaction::create(['user_id' => $user->id, 'type' => 'conversion', 'status' => 'confirmed', 'points' => $points]);

        return $user;
    }

    /** 審査期間が過ぎた承認済みの申請を作る（発行のジョブはここでは動かさない） */
    private function approvedRequest(int $points = 1000): WithdrawalRequest
    {
        $request = app(WithdrawalService::class)->request($this->member(), $points, 'digital_gift');
        $request->forceFill(['status' => WithdrawalRequest::STATUS_APPROVED, 'reviewable_after' => now()->subDay()])->save();

        return $request->fresh();
    }

    private static function giftJson(): array
    {
        return [
            'code' => 'k0r8jlv8bfxuiehtahu3wkqo92',
            'url' => 'https://demo.digital-gift.jp/user?code=k0r8jlv8bfxuiehtahu3wkqo92',
            'price' => 1000,
            'expire_at' => '2027-03-17T12:34:56+09:00',
            'resource_id' => 'DGT-ABC1234567XYZ',
        ];
    }

    public function test_methods_are_listed_with_denominations_and_logo_only_when_purchase_id_is_set(): void
    {
        $this->asApiHost()->getJson('/v1/exchange-methods')
            ->assertOk()
            ->assertJsonMissing(['code' => 'dg_bank'])
            ->assertJsonFragment(['code' => 'digital_gift', 'denominations' => range(1000, 10000, 500), 'min_points' => 1000, 'logo' => '/images/exchange/digital-gift.png', 'requires_recipient' => false]);
    }

    public function test_range_denominations_expand_to_every_step(): void
    {
        // 既定値: 銀行振込は1,000〜30,000円の1,000円単位、デジタルギフトは1,000〜10,000円の500円単位（2026-12-22 クライアント）
        $config = file_get_contents(config_path('poifo.php'));
        $this->assertStringContainsString("'1000-30000/1000'", $config);
        $this->assertStringContainsString("'1000-10000/500'", $config);

        $bank = ExchangeMethod::fromConfig('dg_bank', array_merge(config('poifo.exchange_methods.dg_bank'), ['denominations' => '4000-30000/1000']));
        $this->assertSame(range(4000, 30000, 1000), $bank->denominations);
        $this->assertSame(4000, $bank->minPoints);
        $this->assertSame(1000, $bank->denominationStep());

        $listed = ExchangeMethod::fromConfig('dg_bank', array_merge(config('poifo.exchange_methods.dg_bank'), ['denominations' => '4000,10000,30000']));
        $this->assertSame([4000, 10000, 30000], $listed->denominations);
        $this->assertNull($listed->denominationStep());
    }

    public function test_manual_bank_transfer_is_hidden_by_default(): void
    {
        // phpunit.xml ではテストのために open にしているので、既定値（.env に書かないとき）を確かめる
        $this->assertStringContainsString("env('POIFO_EXCHANGE_BANK_TRANSFER_STATUS', 'hidden')", file_get_contents(config_path('poifo.php')));
    }

    public function test_request_needs_one_of_the_denominations_and_no_bank_account(): void
    {
        $user = $this->member();

        $this->actingAs($user)->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 1200, 'method' => 'digital_gift'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('points')
            ->assertJsonFragment(['points' => ['1,000P〜10,000P の 500P 単位で申請してください。']]);

        // 最低は1,000円（500円は選べない）・上限は10,000円。申請APIの回数制限にかからないよう、条件のチェックを直接確かめる
        $method = ExchangeMethod::fromConfig('digital_gift', config('poifo.exchange_methods.digital_gift'));
        foreach ([500, 10500] as $points) {
            try {
                $method->assertPoints($points);
                $this->fail("{$points}P は申請できないはず");
            } catch (WithdrawalException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->actingAs($user)->asApiHost()->postJson('/v1/me/withdrawals', ['points' => 1000, 'method' => 'digital_gift'])
            ->assertCreated()
            ->assertJsonPath('data.exchange_method', 'digital_gift')
            ->assertJsonPath('data.amount_yen', 1000);

        $request = WithdrawalRequest::sole();
        $this->assertSame(['purchase_id' => self::PURCHASE], $request->recipient_snapshot);
        $this->assertSame('ポイント交換（デジタルギフト®）', PointTransaction::where('withdrawal_request_id', $request->id)->value('description'));
    }

    public function test_approving_queues_the_issue_job_on_the_digital_gift_queue(): void
    {
        Queue::fake();
        $request = app(WithdrawalService::class)->request($this->member(), 1000, 'digital_gift');
        $request->forceFill(['reviewable_after' => now()->subDay()])->save();

        app(WithdrawalService::class)->approve($request, Admin::factory()->create());

        Queue::assertPushedOn('digital-gift', IssueDigitalGift::class, fn (IssueDigitalGift $job) => $job->withdrawalRequestId === $request->id);
    }

    public function test_issue_success_completes_the_request_and_mails_the_url(): void
    {
        Mail::fake();
        Http::fake([self::GIFTS_URL.'*' => Http::response([
            'request' => ['id' => 'x', 'payload' => ['price' => 1000]],
            'gift' => self::giftJson(),
            'payment' => ['total' => 1055, 'price' => 1000, 'commission' => 50, 'commission_tax' => 5, 'currency' => 'JPY'],
            'errors' => [],
        ])]);
        $request = $this->approvedRequest();

        $this->assertSame(GiftIssuer::ISSUED, app(GiftIssuer::class)->issue($request->id));

        $request->refresh();
        $this->assertSame('paid', $request->status);
        $this->assertSame(self::giftJson()['url'], $request->gift_url);
        $this->assertSame(1055, $request->gift_payment_total);
        $this->assertSame('DGT-ABC1234567XYZ', $request->gift_resource_id);
        $this->assertNull($request->paid_by);
        // URL は暗号化して保存する
        $this->assertStringNotContainsString('k0r8jlv8', (string) DB::table('withdrawal_requests')->value('gift_url'));

        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r['price'] === 1000
            && $r->header('x-realpay-gift-api-request-id')[0] === $request->gift_request_id);
        Mail::assertQueued(GiftIssuedMail::class, fn (GiftIssuedMail $m) => $m->hasTo($request->user->email) && $m->giftUrl === self::giftJson()['url']);

        // 交換履歴に受け取り用URLが出る（本人だけ）
        $this->actingAs($request->user)->asApiHost()->getJson('/v1/me/withdrawals')
            ->assertJsonPath('data.0.status', 'paid')
            ->assertJsonPath('data.0.gift.url', self::giftJson()['url']);
    }

    public function test_conflict_recovers_the_already_issued_gift(): void
    {
        Mail::fake();
        Http::fake(fn (Request $r) => $r->method() === 'POST'
            ? Http::response(['errors' => ['headers.x-realpay-gift-api-request-id is conflict']], 409)
            : Http::response(['gift' => [self::giftJson()], 'errors' => []]));
        $request = $this->approvedRequest();

        $this->assertSame(GiftIssuer::ISSUED, app(GiftIssuer::class)->issue($request->id));
        $this->assertSame('paid', $request->fresh()->status);
        $this->assertNull($request->fresh()->gift_payment_total);
        // 照会ではリクエストIDをクエリにだけ入れる（ヘッダーに入れると 409 になる）
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && str_contains($r->url(), 'request_id='.$request->fresh()->gift_request_id)
            && ! $r->hasHeader('x-realpay-gift-api-request-id'));
    }

    public function test_timeout_without_a_gift_keeps_the_same_request_id_for_retry(): void
    {
        Mail::fake();
        $recovered = false;
        Http::fake(function (Request $r) use (&$recovered) {
            if ($recovered) {
                return Http::response(['gift' => self::giftJson(), 'payment' => ['total' => 1055], 'errors' => []]);
            }
            if ($r->method() === 'POST') {
                throw new ConnectionException('timed out');
            }

            return Http::response(['errors' => ['request_id is not found']], 400);
        });
        $request = $this->approvedRequest();

        $this->assertSame(GiftIssuer::RETRY, app(GiftIssuer::class)->issue($request->id));

        $after = $request->fresh();
        $this->assertSame('approved', $after->status);
        $this->assertNotNull($after->gift_request_id);
        $this->assertStringContainsString('まだ発行されていません', $after->gift_error);

        // やり直しでは同じリクエストIDで送る
        $recovered = true;
        $this->assertSame(GiftIssuer::ISSUED, app(GiftIssuer::class)->issue($request->id));

        $ids = Http::recorded(fn (Request $r) => $r->method() === 'POST')->map(fn ($pair) => $pair[0]->header('x-realpay-gift-api-request-id')[0])->unique();
        $this->assertSame([$after->gift_request_id], $ids->values()->all());
        $this->assertSame('paid', $request->fresh()->status);
        $this->assertNull($request->fresh()->gift_error);
    }

    public function test_insufficient_deposit_drops_the_request_id_and_alerts_once(): void
    {
        Mail::fake();
        Http::fake([self::GIFTS_URL.'*' => Http::response(['request' => ['id' => 'x'], 'errors' => ['insufficient deposit']], 400)]);
        $request = $this->approvedRequest();

        $this->assertSame(GiftIssuer::FAILED, app(GiftIssuer::class)->issue($request->id));

        $after = $request->fresh();
        $this->assertSame('approved', $after->status);
        $this->assertNull($after->gift_request_id);
        $this->assertStringContainsString('デポジット', $after->gift_error);
        Mail::assertQueued(AdminAlert::class, 1);

        // 同じ理由のやり直しでは、管理者にもう一度送らない
        app(GiftIssuer::class)->issue($request->id);
        Mail::assertQueued(AdminAlert::class, 1);

        // 管理画面の一覧に、発行できていない理由と日時が出る（gift_error_at を日時として扱う）
        $this->actingAs(Admin::factory()->create(), 'admin')->asAdminHost()
            ->get('/withdrawals?month='.$after->created_at->format('Y-m'))
            ->assertOk()
            ->assertSee('発行できていません')
            ->assertSee($after->fresh()->gift_error_at->format('n/j H:i'));
    }

    public function test_gift_requests_cannot_be_marked_paid_by_hand(): void
    {
        $request = $this->approvedRequest();

        $this->expectException(WithdrawalException::class);
        app(WithdrawalService::class)->markPaid($request, Admin::factory()->create());
    }

    public function test_issue_pending_requeues_approved_requests_without_a_gift(): void
    {
        $pending = $this->approvedRequest();
        $done = $this->approvedRequest();
        $done->forceFill(['status' => 'paid', 'gift_url' => 'https://example.com/g'])->save();
        Queue::fake();

        $this->artisan('digital-gift:issue-pending')->assertSuccessful();

        Queue::assertPushed(IssueDigitalGift::class, 1);
        Queue::assertPushed(IssueDigitalGift::class, fn (IssueDigitalGift $job) => $job->withdrawalRequestId === $pending->id);
    }

    public function test_create_purchase_sends_denominations_and_brands(): void
    {
        Http::fake(['demo.digital-gift.jp/api/partner/purchases' => Http::response(['purchase' => ['id' => self::PURCHASE]])]);

        $this->artisan('digital-gift:create-purchase digital_gift')
            ->expectsConfirmation('Create a purchase ID with these settings?', 'yes')
            ->expectsOutputToContain('DIGITAL_GIFT_PURCHASE_ID_DIGITAL_GIFT='.self::PURCHASE)
            ->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r['prices'] === range(1000, 10000, 500)
            && in_array('amazon', $r['brands'], true)
            && in_array('allbank', $r['brands'], true)
            && ! in_array('paypal', $r['brands'], true)
            && $r['is_strict'] === false
            && str_starts_with($r->header('x-realpay-gift-api-request-id')[0], 'poifo-purchase-'));
    }
}
