<?php

namespace App\Services\Contact;

use App\Mail\ContactCopyMail;
use App\Mail\ContactMail;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * お問い合わせフォーム（機能仕様 11.2）。内容は運営のアドレスにメールで届け、DB には保存しない。
 *
 * - 運営宛ては同期で送る（送れなかったら画面にエラーを出し、入力した内容を消さないため）
 * - 送った人への受付の知らせはキューで送る。内容の写しは付けない（任意のアドレスに送れるので、迷惑メールの中継に使われないように）
 */
class ContactService
{
    /** お問い合わせの種類（コード => 画面・件名に出す名前） */
    public const CATEGORIES = [
        'points' => 'ポイント・成果について',
        'exchange' => 'ポイント交換（換金）について',
        'account' => 'アカウント・ログインについて',
        'referral' => '友達紹介について',
        'privacy' => '個人情報の取扱い（開示等の請求）',
        'other' => 'その他',
    ];

    /** 本文の URL がこれより多いものは送らない（宣伝の書き込み対策） */
    public const MAX_URLS = 3;

    /**
     * @param  array{name: string, email: string, category: string, campaign?: ?string, used_on?: ?string, body: string}  $input
     */
    public function send(array $input, ?User $user, string $ipKey): void
    {
        $to = (string) config('poifo.contact.to_address');
        if ($to === '') {
            throw new ContactException('現在お問い合わせを受け付けられません。しばらくしてからお試しください。');
        }

        if (preg_match_all('~https?://~i', $input['body']) > self::MAX_URLS) {
            throw new ContactException('お問い合わせ内容に URL が多すぎるため送信できません。URL を減らしてお試しください。', 'body');
        }

        // 同じ IP から1時間5回まで。入力ミスで弾いたものは数えない
        $limitKey = 'contact:'.$ipKey;
        $perHour = (int) config('poifo.contact.per_hour', 5);
        if (RateLimiter::tooManyAttempts($limitKey, $perHour)) {
            throw new ContactException('お問い合わせの送信は1時間に'.$perHour.'回までです。しばらくしてからお試しください。');
        }
        RateLimiter::hit($limitKey, 3600);

        $data = [
            'name' => $input['name'],
            'email' => $input['email'],
            'category' => self::CATEGORIES[$input['category']],
            'campaign' => $input['category'] === 'points' ? ($input['campaign'] ?? null) : null,
            'used_on' => $input['category'] === 'points' ? ($input['used_on'] ?? null) : null,
            'body' => $input['body'],
            // ログイン中なら会員ID と登録日を付ける（問い合わせのたびに聞かずに済む）
            'member_uid' => $user?->uid,
            'member_registered_at' => $user?->created_at?->format('Y-m-d'),
            'member_status' => $user ? (User::STATUS_LABELS[$user->status] ?? $user->status) : null,
            'sent_at' => now()->format('Y-m-d H:i'),
        ];

        try {
            Mail::to($to)->send(new ContactMail($data));
        } catch (Throwable $e) {
            // 本文（個人情報）はログに出さない
            Log::error('お問い合わせのメールを送れませんでした', ['error' => $e->getMessage()]);
            throw new ContactException('送信できませんでした。時間をおいてもう一度お試しください。');
        }

        // 受付の知らせは定型文だけ（入力内容を載せると、他人のアドレス宛ての宣伝メールの中継に使われる）
        Mail::to($input['email'])->queue(new ContactCopyMail);
    }
}
