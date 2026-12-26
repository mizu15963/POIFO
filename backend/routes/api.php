<?php

use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\EmailController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\ExchangeMethodController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\MaintenanceController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\MemberNoticeController;
use App\Http\Controllers\Api\NewsController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\WithdrawalController;
use App\Http\Middleware\EnsureMemberIsActive;
use App\Http\Middleware\RecordMemberActivity;
use Illuminate\Support\Facades\Route;

// 会員向け API（https://api.<domain>/v1/...）。フロントは fetch(..., { credentials: 'include' }) で呼ぶ
Route::prefix('v1')->middleware('throttle:member-api')->group(function () {
    Route::get('/campaigns', [CampaignController::class, 'index']);
    Route::get('/campaigns/{campaign}', [CampaignController::class, 'show']);
    Route::get('/campaign-categories', [CampaignController::class, 'categories']);
    Route::get('/events', [EventController::class, 'index']);
    // ポイントの交換先と条件（docs/specs/functional-spec.md 7章）
    Route::get('/exchange-methods', [ExchangeMethodController::class, 'index']);
    Route::get('/events/{event}', [EventController::class, 'show']);
    // お知らせ（ログインしなくても見られる。docs/specs/functional-spec.md 11.1）
    // メンテナンスの予定（機能仕様 9.5）。メンテナンス中も通す（bootstrap/app.php と CloudFront Function の除外）
    Route::get('/maintenance', [MaintenanceController::class, 'show']);
    Route::get('/news', [NewsController::class, 'index']);
    Route::get('/news/{news}', [NewsController::class, 'show']);
    // 紹介URLのコードが使えるか（紹介ページ S26。総当たりを抑えるため IP 単位でも絞る）
    Route::get('/referral/codes/{code}', [ReferralController::class, 'check'])->middleware('throttle:referral-check');

    // お問い合わせフォーム（ログインしなくても送れる。機能仕様 11.2）。同じ IP から1時間5回は ContactService で数える
    Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:contact');

    // メールアドレスの確認リンク（メールアプリで開かれるので、ログインなしで受ける。総当たりを抑えるため IP 単位で絞る）
    Route::post('/email/verify', [EmailController::class, 'verify'])->middleware('throttle:email-verify');

    // RecordMemberActivity: サイトを使った日を記録（KPI の利用者数。機能仕様 9.3）
    Route::middleware(['auth:sanctum', EnsureMemberIsActive::class, RecordMemberActivity::class])->group(function () {
        Route::get('/me', [MeController::class, 'show']);
        Route::get('/me/points', [MeController::class, 'pointHistory']);
        // 案件の利用履歴（マイページのポイント履歴のタブ。docs/specs/functional-spec.md 3.3）
        Route::get('/me/clicks', [MeController::class, 'clicks']);
        // メールアドレスの登録・確認メールの再送・受け取り設定（docs/specs/functional-spec.md 3.5）。
        // 確認メールの送信回数（1時間3回）は、実際に送るときだけ数える（EmailVerificationService）
        Route::post('/me/email', [EmailController::class, 'store']);
        // 利用規約への同意（初回登録 S27。機能仕様 3.5）
        Route::post('/me/terms', [MeController::class, 'agreeTerms'])->middleware('throttle:favorite-update');
        Route::post('/me/email/resend', [EmailController::class, 'resend']);
        Route::put('/me/email/settings', [EmailController::class, 'settings'])->middleware('throttle:favorite-update');
        // お知らせ一覧を開いた日時（未読の数を0にする）
        Route::post('/me/news/seen', [NewsController::class, 'seen']);
        // 自分宛ての個別のお知らせ（機能仕様 11.1.1）
        Route::get('/me/notices', [MemberNoticeController::class, 'index']);
        Route::post('/me/notices/seen', [MemberNoticeController::class, 'seen']);
        Route::get('/me/notices/{notice}', [MemberNoticeController::class, 'show'])->whereNumber('notice');

        // 友達紹介（docs/specs/functional-spec.md 15章）
        Route::get('/me/referral', [ReferralController::class, 'show']);
        Route::get('/me/referral/rewards', [ReferralController::class, 'rewards']);

        // お気に入り（docs/specs/functional-spec.md 4.5）
        Route::get('/me/favorites', [FavoriteController::class, 'index']);
        Route::put('/me/favorites/{campaign}', [FavoriteController::class, 'store'])->middleware('throttle:favorite-update');
        Route::delete('/me/favorites/{campaign}', [FavoriteController::class, 'destroy'])->middleware('throttle:favorite-update');
        Route::post('/logout', [MeController::class, 'logout']);
        // 退会（手続き中の換金申請があるときはできない。docs/specs/functional-spec.md 3.4）
        Route::post('/me/leave', [MeController::class, 'leave'])->middleware('throttle:withdrawal-request');

        // 換金申請（更新系は CSRF トークンが必要。フロントは withCsrf() を通す）。
        // 回数制限は会員単位（AppServiceProvider::configureRateLimiting）
        Route::get('/me/withdrawals', [WithdrawalController::class, 'index']);

        // イベントへの参加・取り消し（docs/specs/functional-spec.md 8.2）
        Route::post('/events/{event}/participation', [EventController::class, 'join'])->middleware('throttle:event-participation');
        Route::delete('/events/{event}/participation', [EventController::class, 'cancel'])->middleware('throttle:event-participation');
        Route::post('/me/withdrawals', [WithdrawalController::class, 'store'])->middleware('throttle:withdrawal-request');
    });
});
