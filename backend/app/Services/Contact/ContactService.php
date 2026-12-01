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
 * - 種類ごとに、調べるのに要る項目を運営側で決めて聞く（聞き返しを減らす。2026-12-01 yamada さん、モッピーを参考）
 * - ポイント・換金・紹介は会員の記録を調べるので、ログインしてから送ってもらう。ログインできない人の窓口として、
 *   アカウント・個人情報・その他はログインなしでも送れる
 * - 運営宛ては同期で送る（送れなかったら画面にエラーを出し、入力した内容を消さないため）
 * - 送った人への受付の知らせはキューで送る。内容の写しは付けない（任意のアドレスに送れるので、迷惑メールの中継に使われないように）
 *
 * フロント（frontend/src/lib/contact.ts）にも同じ定義があるので、変えたら両方を直す。
 */
class ContactService
{
    /**
     * お問い合わせの種類。label は画面・件名に出す名前、login はログインが要るか、fields は追加で聞く項目。
     * 項目の options はコード => 画面・メールに出す名前。
     */
    public const CATEGORIES = [
        'points' => [
            'label' => 'ポイント・成果について',
            'login' => true,
            'fields' => [
                'campaign' => ['label' => '案件名', 'rules' => ['required', 'string', 'max:100']],
                'used_on' => ['label' => '利用した日', 'rules' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']],
                'situation' => ['label' => '状況', 'rules' => ['required'], 'options' => [
                    'not_credited' => 'ポイントが反映されない',
                    'pending' => '判定中のまま変わらない',
                    'rejected' => '否認された',
                ]],
            ],
        ],
        'exchange' => [
            'label' => 'ポイント交換（換金）について',
            'login' => true,
            'fields' => [
                'requested_on' => ['label' => '申請日', 'rules' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']],
                'requested_points' => ['label' => '申請したポイント', 'rules' => ['nullable', 'integer', 'min:1', 'max:100000000']],
            ],
        ],
        'referral' => [
            'label' => '友達紹介について',
            'login' => true,
            'fields' => [
                'friend_joined' => ['label' => '紹介した友達が登録したおおよその時期', 'rules' => ['nullable', 'string', 'max:50']],
            ],
        ],
        'account' => [
            'label' => 'アカウント・ログインについて',
            'login' => false,
            'fields' => [
                'symptom' => ['label' => '症状', 'rules' => ['required'], 'options' => [
                    'cannot_login' => 'ログインできない',
                    'lost_line' => '機種変更などで LINE を引き継げなかった',
                    'other' => 'その他',
                ]],
                'line_name' => ['label' => 'LINE の表示名', 'rules' => ['nullable', 'string', 'max:50']],
            ],
        ],
        'privacy' => [
            'label' => '個人情報の取扱い（開示等の請求）',
            'login' => false,
            'fields' => [
                'request_type' => ['label' => '請求の内容', 'rules' => ['required'], 'options' => [
                    'disclosure' => '開示',
                    'correction' => '訂正・追加・削除',
                    'suspension' => '利用停止・消去・第三者提供の停止',
                    'other' => 'その他',
                ]],
                'is_member' => ['label' => '会員かどうか', 'rules' => ['required'], 'options' => [
                    'member' => '会員',
                    'former' => '退会した',
                    'non_member' => '会員ではない',
                ]],
            ],
        ],
        'other' => [
            'label' => 'その他',
            'login' => false,
            'fields' => [],
        ],
    ];

    /** 本文の URL がこれより多いものは送らない（宣伝の書き込み対策） */
    public const MAX_URLS = 3;

    /**
     * 種類ごとの追加項目のバリデーションルール（コントローラで使う）。選択肢の項目は options のコードだけ受け付ける
     *
     * @return array<string, array<int, mixed>>
     */
    public static function fieldRules(string $category): array
    {
        $rules = [];
        foreach (self::CATEGORIES[$category]['fields'] ?? [] as $key => $field) {
            $rules[$key] = isset($field['options'])
                ? [...$field['rules'], 'string', 'in:'.implode(',', array_keys($field['options']))]
                : $field['rules'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public static function fieldLabels(string $category): array
    {
        return array_map(fn (array $f) => $f['label'], self::CATEGORIES[$category]['fields'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $input  バリデーション済みの入力（name, email, category, body と種類ごとの項目）
     */
    public function send(array $input, ?User $user, string $ipKey): void
    {
        $category = self::CATEGORIES[$input['category']];

        if ($category['login'] && $user === null) {
            throw new ContactException('この種類のお問い合わせは、ログインしてからお送りください。ログインできない場合は「アカウント・ログインについて」を選んでください。', 'category');
        }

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

        // 種類ごとの項目を「名前 => 値」にする（選択肢はコードを名前に直す。未入力は（未入力））
        $details = [];
        foreach ($category['fields'] as $key => $field) {
            $value = $input[$key] ?? null;
            if (isset($field['options']) && $value !== null) {
                $value = $field['options'][$value] ?? $value;
            }
            $details[$field['label']] = ($value === null || $value === '') ? '（未入力）' : (string) $value;
        }

        $data = [
            'name' => $input['name'],
            'email' => $input['email'],
            'category' => $category['label'],
            'details' => $details,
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
