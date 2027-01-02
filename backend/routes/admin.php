<?php

use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\CampaignCategoryController;
use App\Http\Controllers\Admin\CampaignController;
use App\Http\Controllers\Admin\CampaignInviteController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\HomeController;
use App\Http\Controllers\Admin\KpiController;
use App\Http\Controllers\Admin\MaintenanceController;
use App\Http\Controllers\Admin\MemberController;
use App\Http\Controllers\Admin\MemberNoticeController;
use App\Http\Controllers\Admin\NewsController;
use App\Http\Controllers\Admin\PostbackController;
use App\Http\Controllers\Admin\ReferralController;
use App\Http\Controllers\Admin\WikiController;
use App\Http\Controllers\Admin\WithdrawalController;
use App\Models\Admin;
use App\Models\PostbackLog;
use App\Models\User;
use Illuminate\Support\Facades\Route;

// 管理画面（https://admin.<domain>/）。WAF と nginx で IP 制限、ログインはパスワード＋二要素認証。
// 機能の仕様は docs/specs/functional-spec.md 9章、画面は docs/specs/screen-spec.md 4章
Route::model('member', User::class);
Route::model('log', PostbackLog::class);
Route::model('adminUser', Admin::class);

Route::name('admin.')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/two-factor/challenge', [AuthController::class, 'showChallenge'])->name('two-factor.challenge');
    Route::post('/two-factor/challenge', [AuthController::class, 'challenge']);
    Route::get('/two-factor/setup', [AuthController::class, 'showSetup'])->name('two-factor.setup');
    Route::post('/two-factor/setup', [AuthController::class, 'setup']);

    Route::middleware(['auth:admin', 'admin.active'])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/', HomeController::class)->name('home');

        // KPI（会員・案件・成果・換金の数を日別・月別に。機能仕様 9.3）
        Route::get('/kpi', [KpiController::class, 'index'])->name('kpi.index');
        Route::get('/kpi/export', [KpiController::class, 'export'])->name('kpi.export');

        // 換金申請（確認して承認・却下。承認するとデジタルギフト®を自動で発行する）
        Route::get('/withdrawals', [WithdrawalController::class, 'index'])->name('withdrawals.index');
        Route::post('/withdrawals/bulk', [WithdrawalController::class, 'bulk'])->name('withdrawals.bulk');

        // 案件の表示設定（GF Rewards の案件の中身は取り込むので変えない）
        Route::get('/campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
        Route::put('/campaigns/{campaign}', [CampaignController::class, 'update'])->name('campaigns.update');
        // AD.TRACK・自社の案件の登録・編集と CSV（機能仕様 4.9）
        Route::get('/campaigns/create', [CampaignController::class, 'create'])->name('campaigns.create');
        Route::post('/campaigns', [CampaignController::class, 'store'])->name('campaigns.store');
        Route::get('/campaigns/{campaign}/edit', [CampaignController::class, 'edit'])->name('campaigns.edit');
        Route::put('/campaigns/{campaign}/content', [CampaignController::class, 'updateContent'])->name('campaigns.update-content');
        Route::get('/campaigns/export', [CampaignController::class, 'export'])->name('campaigns.export');
        Route::get('/campaigns/import', [CampaignController::class, 'importForm'])->name('campaigns.import');
        Route::post('/campaigns/import', [CampaignController::class, 'importPreview'])->name('campaigns.import.preview');
        Route::post('/campaigns/import/apply', [CampaignController::class, 'importApply'])->name('campaigns.import.apply');
        // 招待URL限定の案件の招待URL（機能仕様 4.11）
        Route::get('/campaigns/{campaign}/invites', [CampaignInviteController::class, 'index'])->name('campaigns.invites.index');
        Route::post('/campaigns/{campaign}/invites', [CampaignInviteController::class, 'store'])->name('campaigns.invites.store');
        Route::post('/campaigns/{campaign}/invites/{invite}/revoke', [CampaignInviteController::class, 'revoke'])->name('campaigns.invites.revoke');
        // 動作確認用のダミー案件（機能仕様 4.6、公開前に消す）
        Route::post('/campaigns/dummies', [CampaignController::class, 'storeDummies'])->name('campaigns.dummies.store');
        Route::delete('/campaigns/dummies', [CampaignController::class, 'destroyDummies'])->name('campaigns.dummies.destroy');

        // カテゴリと ASP のカテゴリの対応表（機能仕様 4.7）
        Route::get('/campaign-categories', [CampaignCategoryController::class, 'index'])->name('campaign-categories.index');
        Route::put('/campaign-categories', [CampaignCategoryController::class, 'update'])->name('campaign-categories.update');
        Route::post('/campaign-categories', [CampaignCategoryController::class, 'store'])->name('campaign-categories.store');
        Route::put('/campaign-categories/mappings', [CampaignCategoryController::class, 'updateMappings'])->name('campaign-categories.mappings.update');
        Route::delete('/campaign-categories/{category}', [CampaignCategoryController::class, 'destroy'])->name('campaign-categories.destroy');

        // イベントと参加者
        Route::resource('events', EventController::class);
        Route::post('/events/{event}/participants/check', [EventController::class, 'check'])->name('events.check');
        Route::post('/events/{event}/participants/check-by-code', [EventController::class, 'checkByCode'])->name('events.check-by-code');
        Route::get('/events/{event}/participants/export', [EventController::class, 'export'])->name('events.export');

        // お知らせ（docs/specs/functional-spec.md 11.1）
        Route::resource('news', NewsController::class)->except(['show'])->parameters(['news' => 'news']);

        // 会員1人ずつに宛てた個別のお知らせ（機能仕様 11.1.1）
        Route::get('/member-notices', [MemberNoticeController::class, 'index'])->name('member-notices.index');
        Route::get('/member-notices/create', [MemberNoticeController::class, 'create'])->name('member-notices.create');
        Route::post('/member-notices', [MemberNoticeController::class, 'store'])->name('member-notices.store');
        Route::delete('/member-notices/{notice}', [MemberNoticeController::class, 'destroy'])->name('member-notices.destroy');

        // メンテナンスの予定（サイト上部の告知と、直前の案件の停止。機能仕様 9.5）
        Route::get('/maintenance', [MaintenanceController::class, 'edit'])->name('maintenance.edit');
        Route::put('/maintenance', [MaintenanceController::class, 'update'])->name('maintenance.update');
        Route::delete('/maintenance', [MaintenanceController::class, 'destroy'])->name('maintenance.destroy');

        // 会員
        Route::get('/members', [MemberController::class, 'index'])->name('members.index');
        Route::get('/members/{member}', [MemberController::class, 'show'])->name('members.show');
        Route::post('/members/{member}/suspend', [MemberController::class, 'suspend'])->name('members.suspend');
        Route::post('/members/{member}/resume', [MemberController::class, 'resume'])->name('members.resume');
        Route::post('/members/{member}/points', [MemberController::class, 'adjustPoints'])->name('members.points');

        // 友達紹介（機能仕様 15.7）
        Route::get('/referral-rewards', [ReferralController::class, 'rewards'])->name('referrals.rewards');
        Route::get('/referral-rewards/export', [ReferralController::class, 'export'])->name('referrals.export');
        Route::get('/referral-settings', [ReferralController::class, 'settings'])->name('referrals.settings');
        Route::put('/referral-settings', [ReferralController::class, 'updateSettings'])->name('referrals.settings.update');
        Route::post('/members/{member}/referral/partner', [ReferralController::class, 'partner'])->name('members.referral.partner');
        Route::post('/members/{member}/referral/disable', [ReferralController::class, 'disable'])->name('members.referral.disable');
        Route::post('/members/{member}/referral/enable', [ReferralController::class, 'enable'])->name('members.referral.enable');

        // 成果通知の受信ログと保留
        Route::get('/postbacks', [PostbackController::class, 'index'])->name('postbacks.index');
        Route::get('/postbacks/{log}', [PostbackController::class, 'show'])->name('postbacks.show');
        Route::get('/conversions/held', [PostbackController::class, 'held'])->name('conversions.held');
        Route::post('/conversions/{conversion}/release', [PostbackController::class, 'release'])->name('conversions.release');
        // エラー時の補填: 処理失敗の再処理、会員不明の保留に会員を付ける、確定後に違う状態が届いた成果の確認
        Route::post('/postbacks/{log}/reprocess', [PostbackController::class, 'reprocess'])->name('postbacks.reprocess');
        Route::post('/conversions/{conversion}/assign', [PostbackController::class, 'assign'])->name('conversions.assign');
        Route::post('/conversions/{conversion}/resolve-conflict', [PostbackController::class, 'resolveConflict'])->name('conversions.resolve-conflict');

        // 仕様 wiki（docs/specs/ の文書を章ごとに見る・検索する。機能仕様 9.6）
        Route::get('/wiki', [WikiController::class, 'index'])->name('wiki.index');
        Route::get('/wiki/{document}/{chapter?}', [WikiController::class, 'show'])->name('wiki.show');

        // 管理ユーザの追加・権限変更・停止・削除（管理者だけ。機能仕様 9.4）
        Route::middleware('admin.owner')->group(function () {
            Route::get('/admins', [AdminUserController::class, 'index'])->name('admins.index');
            Route::get('/admins/create', [AdminUserController::class, 'create'])->name('admins.create');
            Route::post('/admins', [AdminUserController::class, 'store'])->name('admins.store');
            Route::get('/admins/{adminUser}/edit', [AdminUserController::class, 'edit'])->name('admins.edit');
            Route::put('/admins/{adminUser}', [AdminUserController::class, 'update'])->name('admins.update');
            Route::post('/admins/{adminUser}/suspend', [AdminUserController::class, 'suspend'])->name('admins.suspend');
            Route::post('/admins/{adminUser}/resume', [AdminUserController::class, 'resume'])->name('admins.resume');
            Route::post('/admins/{adminUser}/password', [AdminUserController::class, 'resetPassword'])->name('admins.password');
            Route::post('/admins/{adminUser}/two-factor-reset', [AdminUserController::class, 'resetTwoFactor'])->name('admins.two-factor-reset');
            Route::delete('/admins/{adminUser}', [AdminUserController::class, 'destroy'])->name('admins.destroy');
        });
    });
});
