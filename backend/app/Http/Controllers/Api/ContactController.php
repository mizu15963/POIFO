<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Contact\ContactException;
use App\Services\Contact\ContactService;
use App\Support\ClientIp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * お問い合わせフォーム（機能仕様 11.2）。ログインしていなくても送れる。
 */
class ContactController extends Controller
{
    public function __construct(private ContactService $contact) {}

    /**
     * お問い合わせを送る。内容は運営のメールアドレスに届き、送った人には受付の知らせ（入力内容は載せない定型文）が届く。
     *
     * ログイン中なら会員ID・登録日をメールに自動で付ける。同じ IP から1時間5回まで。
     * website は画面に見えない入力欄（ボット対策）で、値が入っていたら送ったことにして何もしない。
     * 送れなかったときは form（または body）のエラーで理由を返す。
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'email' => ['required', 'string', 'max:255', 'email:rfc,filter'],
            'category' => ['required', 'string', Rule::in(array_keys(ContactService::CATEGORIES))],
            'campaign' => ['nullable', 'string', 'max:100'],
            'used_on' => ['nullable', 'string', 'max:50'],
            'body' => ['required', 'string', 'max:2000'],
            'agree' => ['accepted'],
            'website' => ['nullable', 'string', 'max:255'],
        ], [
            'name.required' => 'お名前を入力してください。',
            'email.required' => 'メールアドレスを入力してください。',
            'email.email' => 'メールアドレスの形式が正しくありません。',
            'category.required' => 'お問い合わせの種類を選んでください。',
            'body.required' => 'お問い合わせ内容を入力してください。',
            'agree.accepted' => 'プライバシーポリシーへの同意が必要です。',
        ], [
            'name' => 'お名前', 'email' => 'メールアドレス', 'category' => 'お問い合わせの種類',
            'campaign' => '案件名', 'used_on' => '利用した日', 'body' => 'お問い合わせ内容',
        ]);

        // ボット対策の欄に値がある: 送れたように見せて何もしない（ボットに見分けられないように）
        if (($data['website'] ?? '') !== '') {
            return response()->json(['data' => ['sent' => true]]);
        }

        try {
            $this->contact->send($data, $request->user('sanctum'), ClientIp::trusted($request) ?? 'unknown');
        } catch (ContactException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }

        return response()->json(['data' => ['sent' => true]]);
    }
}
