<?php

namespace App\Services\DigitalGift;

use App\Mail\GiftIssuedMail;
use App\Models\WithdrawalRequest;
use App\Services\Alerts\AdminAlerter;
use App\Services\Exchange\ExchangeMethod;
use App\Services\Members\MemberNoticeService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * 承認済みの申請のギフトを発行する（機能仕様 7.7）。キューのジョブ IssueDigitalGift と、30分ごとのやり直しから呼ぶ。
 *
 * 二重発行を防ぐため、申請ごとのリクエストID（先方の冪等キー）を先に保存してから発行 API を呼ぶ。
 * 応答が分からないとき（通信断・409・5xx）は、照会 API で発行済みかを確かめてから決める。
 * 発行できなかったときは理由を申請に残し、承認済みのまま次のやり直しを待つ。
 */
class GiftIssuer
{
    public const ISSUED = 'issued';

    public const RETRY = 'retry';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    public function __construct(private DigitalGiftClient $client, private AdminAlerter $alerter, private MemberNoticeService $notices) {}

    public function issue(int $withdrawalId): string
    {
        // 同じ申請を2つの処理が同時に発行しないように（ロックは共有のキャッシュ＝DB）
        $lock = Cache::lock('digital-gift:issue:'.$withdrawalId, 180);
        if (! $lock->get()) {
            return self::SKIPPED;
        }

        try {
            $r = WithdrawalRequest::find($withdrawalId);

            if (! $r || ! self::needsIssue($r)) {
                return self::SKIPPED;
            }

            $purchaseId = (string) ($r->recipient_snapshot['purchase_id'] ?? '');
            if ($purchaseId === '') {
                return $this->fail($r, '申請に購入IDがありません');
            }

            if (! $r->gift_request_id) {
                // [a-zA-Z0-9_-] で40文字まで。一度使ったIDは先方で使い回せない
                $r->forceFill(['gift_request_id' => 'poifo-'.$r->id.'-'.Str::lower(Str::random(20))])->save();
            }

            try {
                $response = $this->client->issueGift($purchaseId, $r->transferYen(), $r->gift_request_id);
                if ($response->status() === 401) {
                    // ワンタイムパスワードが15秒の区切りをまたいだなど。作り直して同じリクエストIDですぐ送り直す（先方の案内どおり）
                    $response = $this->client->issueGift($purchaseId, $r->transferYen(), $r->gift_request_id);
                }
            } catch (ConnectionException $e) {
                return $this->recover($r, $purchaseId, '通信が切れました（'.Str::limit($e->getMessage(), 80).'）');
            }

            if ($response->successful()) {
                return $this->complete($r, (array) $response->json('gift'), $response->json('payment.total'));
            }

            $status = $response->status();
            $errors = $status === 429 ? [] : array_map('strval', (array) ($response->json('errors') ?? []));
            $reason = trim("HTTP {$status} ".implode(' / ', $errors));

            // 受理済み・処理が分からない → 照会してから決める
            if ($status === 409 || $status >= 500) {
                return $this->recover($r, $purchaseId, $reason);
            }

            // 処理に届いていない → 同じIDで後でやり直す
            if ($status === 429 || $status === 401) {
                return $this->note($r, $reason.'（時間をおいてやり直します）', alert: $status === 401);
            }

            // 400・403 は発行されていない（デポジット不足・発行上限・設定の誤りなど）。次は新しいリクエストIDで送る
            $r->forceFill(['gift_request_id' => null])->save();

            return $this->fail($r, self::explain($errors, $status) ?? $reason);
        } finally {
            $lock->release();
        }
    }

    /** 発行の処理が要る申請か（承認済みのデジタルギフトで、まだ発行していない） */
    public static function needsIssue(WithdrawalRequest $r): bool
    {
        return $r->status === WithdrawalRequest::STATUS_APPROVED
            && in_array($r->exchange_method, ExchangeMethod::DIGITAL_GIFT_CODES, true)
            && ! $r->gift_url;
    }

    /** 発行されたか分からないとき、照会 API で確かめる。発行済みなら回収して完了、未発行なら同じIDで後でやり直す */
    private function recover(WithdrawalRequest $r, string $purchaseId, string $reason): string
    {
        try {
            $found = $this->client->findGift($purchaseId, $r->gift_request_id);
        } catch (ConnectionException) {
            return $this->note($r, $reason.'。照会もできませんでした（時間をおいて確かめます）', alert: false);
        }

        $gift = $found->successful() ? ($found->json('gift.0') ?? null) : null;
        if (is_array($gift) && ! empty($gift['url'])) {
            return $this->complete($r, $gift, null);
        }

        return $this->note($r, $reason.'。まだ発行されていません（同じリクエストIDでやり直します）', alert: false);
    }

    /** @param array<string, mixed> $gift */
    private function complete(WithdrawalRequest $r, array $gift, mixed $paymentTotal): string
    {
        if (empty($gift['url'])) {
            return $this->fail($r, '発行の応答にURLがありませんでした');
        }

        $done = DB::transaction(function () use ($r, $gift, $paymentTotal) {
            $locked = WithdrawalRequest::query()->lockForUpdate()->find($r->id);
            if (! $locked || $locked->status !== WithdrawalRequest::STATUS_APPROVED) {
                return false;
            }

            $locked->forceFill([
                'status' => WithdrawalRequest::STATUS_PAID,
                'paid_at' => now(),
                'gift_url' => (string) $gift['url'],
                'gift_resource_id' => isset($gift['resource_id']) ? Str::limit((string) $gift['resource_id'], 64, '') : null,
                'gift_expires_at' => isset($gift['expire_at']) ? CarbonImmutable::parse((string) $gift['expire_at']) : null,
                'gift_payment_total' => is_numeric($paymentTotal) ? (int) $paymentTotal : null,
                'gift_error' => null,
                'gift_error_at' => null,
            ])->save();
            $r->setRawAttributes($locked->getAttributes(), true);
            $this->notices->giftIssued($locked);

            return true;
        });

        if (! $done) {
            // 発行中に却下されたなど。発行したギフトは取り消せないので、管理者に知らせて人が対応する
            $this->alerter->notify('digital-gift-orphan:'.$r->id, 'デジタルギフトを発行しましたが、申請が承認済みではなくなっていました', [
                '申請ID' => $r->id,
                '識別子' => $gift['resource_id'] ?? null,
            ]);

            return self::FAILED;
        }

        try {
            if ($r->user?->email) {
                Mail::to($r->user->email)->queue(new GiftIssuedMail($r));
            }
        } catch (Throwable $e) {
            // メールが送れなくても、ギフトは交換履歴から受け取れる
            Log::error('Failed to queue gift issued mail', ['withdrawal_request_id' => $r->id, 'exception' => $e]);
        }

        return self::ISSUED;
    }

    private function fail(WithdrawalRequest $r, string $reason): string
    {
        $this->note($r, $reason, alert: true);

        return self::FAILED;
    }

    /** 発行できなかった理由を残す。管理者へのメールは、理由が変わったときだけ（やり直しのたびに送らない） */
    private function note(WithdrawalRequest $r, string $reason, bool $alert): string
    {
        $reason = Str::limit($reason, 250);
        $changed = $r->gift_error !== $reason;
        $r->forceFill(['gift_error' => $reason, 'gift_error_at' => now()])->save();

        if ($alert && $changed) {
            $this->alerter->notify('digital-gift-issue:'.$r->id.':'.md5($reason), 'デジタルギフトを発行できませんでした', [
                '申請ID' => $r->id,
                '交換先' => $r->exchangeMethodName(),
                '額面' => number_format($r->transferYen()).'円',
                '理由' => $reason,
                '対応' => '承認済みのまま30分ごとにやり直します。デポジットの入金・発行上限の引き上げ・設定の見直しをしてください',
            ]);
        }

        return self::RETRY;
    }

    /** @param list<string> $errors */
    private static function explain(array $errors, int $status): ?string
    {
        foreach ($errors as $e) {
            if ($e === 'insufficient deposit') {
                return 'デポジットの残高が足りません（insufficient deposit）';
            }
            if ($e === 'forbidden request') {
                return '送信元IPが先方に登録されていません（forbidden request）';
            }
            if ($e === 'price is unavailable') {
                return '額面が購入IDに登録されていません（price is unavailable）。購入IDを作り直してください';
            }
            if ($e === 'purchaseId is not found') {
                return '購入IDが見つかりません（purchaseId is not found）';
            }
        }

        return $status === 403 ? '発行金額の上限に達しました（payment limit has been exceeded）' : null;
    }
}
