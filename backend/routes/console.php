<?php

use App\Jobs\IssueDigitalGift;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Conversion;
use App\Models\WithdrawalRequest;
use App\Services\Campaigns\ManualCampaigns;
use App\Services\Conversions\ConversionLedger;
use App\Services\DigitalGift\DigitalGiftClient;
use App\Services\Exchange\ExchangeMethod;
use App\Services\Exchange\ExchangeMethods;
use App\Services\GfRewards\CampaignSynchronizer;
use App\Services\Monitoring\Heartbeat;
use App\Services\Points\PointExpiry;
use App\Services\Release\ReleaseReset;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

// 案件の取得（GF Rewards 案件連携API は1時間60回まで）。2026-12-04 の提携終了にあわせて、15分ごとのスケジュールから外した
// （キーが空のまま動くと毎回エラーになるため。機能仕様 4.1）。コマンドは残してあり、手で流せば動く
Artisan::command('gf:sync-campaigns', function (CampaignSynchronizer $sync) {
    $result = $sync->sync();
    $this->info("案件を同期しました: 更新 {$result['upserted']} 件 / 掲載終了 {$result['removed']} 件");
})->purpose('GF Rewards の案件一覧を取得して campaigns テーブルに保存する');

// 管理画面で登録した案件（AD.TRACK・自社）の会員向けポイントを、今のインセンティブ率で計算し直す（機能仕様 5.4）。
// 率（POIFO_ADTRACK_INCENTIVE_RATE）を変えたあとに流す。成果のポイントは変えない
Artisan::command('campaigns:recalculate-points', function (ManualCampaigns $campaigns) {
    $count = $campaigns->recalculateAll();
    $this->info("案件のポイントを計算し直しました: {$count} 件");
})->purpose('管理画面で登録した案件の会員向けポイントを、今のインセンティブ率で計算し直す');

// ポイントの有効期限切れ（最後に確定ポイントを獲得した日から180日。機能仕様 5.3）。毎日1回、深夜に失効させる
Artisan::command('points:expire', function (PointExpiry $expiry) {
    $count = $expiry->expireDue();
    $this->info("有効期限切れのポイントを失効させました: {$count} 人");
})->purpose('有効期限が過ぎた会員のポイントを失効させる');

Schedule::command('points:expire')->dailyAt('03:10')->withoutOverlapping()->onOneServer();

// 外部監視の合図（CloudWatch。止まったら terraform/app/monitoring.tf のアラームがメールする。機能仕様 11.3）
Artisan::command('monitor:heartbeat', function (Heartbeat $heartbeat) {
    $heartbeat->beat();
})->purpose('外部監視の合図を CloudWatch に送り、キューに合図のジョブを入れる');

Schedule::command('monitor:heartbeat')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// 管理者の追加（最初の1人はこれで作る。2人目からは管理画面の「管理ユーザ」でも追加できる）。
// 権限は「管理者」（owner）。パスワードは対話で入力し、コマンド履歴に残さない
Artisan::command('admin:create {email} {name}', function (string $email, string $name) {
    if (Admin::withTrashed()->where('email', Str::lower($email))->exists()) {
        $this->error('このメールアドレスの管理者は既にいます（削除した管理ユーザを含みます）。');

        return 1;
    }

    $password = $this->secret('パスワード（12文字以上）');

    if (mb_strlen((string) $password) < 12 || $password !== $this->secret('もう一度入力')) {
        $this->error('パスワードが短いか、一致しません。');

        return 1;
    }

    Admin::create(['email' => Str::lower($email), 'name' => $name, 'password' => $password, 'role' => Admin::ROLE_OWNER, 'is_active' => true]);
    $this->info('管理者を作成しました。初回ログイン時に二要素認証を登録します。');
})->purpose('管理画面の管理者を追加する');

// スマホ紛失などで二要素認証をやり直すとき。次回ログイン時に登録画面が出る
Artisan::command('admin:reset-two-factor {email}', function (string $email) {
    $admin = Admin::firstWhere('email', Str::lower($email));

    if (! $admin) {
        $this->error('管理者が見つかりません。');

        return 1;
    }

    $admin->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_timestep' => null])->save();
    AdminAuditLog::create(['admin_id' => $admin->id, 'action' => 'two_factor.reset_by_cli', 'target_type' => 'admin', 'target_id' => $admin->id]);
    $this->info('二要素認証をリセットしました。');
})->purpose('管理者の二要素認証をリセットする');

// 保留中の成果（ポイントを確定していない成果通知）の一覧。管理画面ができるまでの運用用
Artisan::command('postback:held', function () {
    $rows = Conversion::query()->whereNotNull('hold_reason')->orderBy('id')->get()
        ->map(fn (Conversion $c) => [
            $c->id,
            $c->cv_id,
            $c->user_id ?? '-',
            $c->external_campaign_id.' / '.$c->cv_action_id,
            $c->status,
            $c->points,
            $c->expected_points ?? '-',
            Conversion::HOLD_REASONS[$c->hold_reason] ?? $c->hold_reason,
            $c->held_at?->format('Y-m-d H:i'),
        ]);

    $this->table(['ID', 'cv_id', '会員ID', '案件 / 成果地点', '状態', '通知ポイント', '案件情報のポイント', '保留の理由', '保留日時'], $rows);
})->purpose('保留中の成果を一覧する');

// 管理者が確認した保留を解除し、ASP 側の状態を台帳に反映する（承認済みならポイントを確定）。操作は監査ログに残す
Artisan::command('postback:release {conversion : 成果のID（postback:held の ID 列）} {--by= : 確認した管理者のメールアドレス}', function (ConversionLedger $handler) {
    $admin = Admin::firstWhere('email', Str::lower((string) $this->option('by')));
    if (! $admin) {
        $this->error('--by に管理者のメールアドレスを指定してください。');

        return 1;
    }

    $conversion = Conversion::find((int) $this->argument('conversion'));
    if (! $conversion) {
        $this->error('成果が見つかりません。');

        return 1;
    }

    $this->table(['cv_id', '会員ID', '状態', '通知ポイント', '案件情報のポイント', '保留の理由'], [[
        $conversion->cv_id, $conversion->user_id ?? '-', $conversion->status, $conversion->points,
        $conversion->expected_points ?? '-', Conversion::HOLD_REASONS[$conversion->hold_reason] ?? ($conversion->hold_reason ?? '-'),
    ]]);

    if (! $this->confirm('この成果の保留を解除しますか（承認済みなら通知ポイントで確定します）', false)) {
        return 1;
    }

    $reason = $conversion->hold_reason;

    try {
        $result = $handler->releaseHold($conversion->id);
    } catch (RuntimeException $e) {
        $this->error($e->getMessage());

        return 1;
    }

    AdminAuditLog::create([
        'admin_id' => $admin->id,
        'action' => 'conversion.release_hold_by_cli',
        'target_type' => 'conversion',
        'target_id' => $conversion->id,
        'payload' => ['hold_reason' => $reason, 'points' => $conversion->points, 'transaction_status' => $result['transaction_status']],
    ]);

    $this->info('保留を解除しました（台帳: '.$result['transaction_status'].'）。');
})->purpose('保留中の成果を確認のうえ解除する');

// デジタルギフトの疎通確認。受取先一覧（GET /brands）を取って表示する。表示されればアクセスキー・TOTP・送信元IPがすべて正しい
Artisan::command('digital-gift:brands', function (DigitalGiftClient $client) {
    $rows = array_map(fn (array $b) => [
        $b['code'] ?? '',
        $b['name'] ?? '',
        ($b['price']['type'] ?? '') === 'range'
            ? ($b['price']['range']['min'] ?? '').'〜'.($b['price']['range']['max'] ?? '').'円'
            : implode(', ', $b['price']['enums'] ?? []).'円',
    ], $client->brands());

    $this->info('接続先: '.config('poifo.digital_gift.base_url'));
    $this->table(['コード', '受取先', '金額'], $rows);
    $this->info('受取先 '.count($rows).' 件。疎通確認OKです');
})->purpose('デジタルギフトの受取先一覧を取得して疎通を確認する');

// デジタルギフトの購入IDを作る（交換先ごとに1つ。機能仕様 7.7）。額面は交換先の設定、受取先は config の digital_gift.brands。
// 出た ID をサーバの .env（DIGITAL_GIFT_PURCHASE_ID_<交換先コードの大文字>）に入れる。作った後は額面・受取先を変えられない
Artisan::command('digital-gift:create-purchase {method : 交換先コード（dg_bank か digital_gift）}', function (DigitalGiftClient $client, ExchangeMethods $methods) {
    $code = (string) $this->argument('method');
    $method = $methods->find($code);

    if (! $method || ! in_array($code, ExchangeMethod::DIGITAL_GIFT_CODES, true) || ! $method->denominations) {
        $this->error('Unknown method: '.$code.'（dg_bank か digital_gift）');

        return 1;
    }

    $brands = array_values(array_filter(array_map('trim', (array) config("poifo.digital_gift.brands.{$code}"))));
    $this->line('Base URL: '.config('poifo.digital_gift.base_url'));
    $this->line('Prices: '.implode(', ', $method->denominations));
    $this->line('Brands: '.implode(', ', $brands));

    if (! $this->confirm('Create a purchase ID with these settings?', true)) {
        return 1;
    }

    $id = $client->createPurchase($method->denominations, $brands, (string) config('poifo.digital_gift.gift_name'), (string) config('poifo.digital_gift.issuer'), 'poifo-purchase-'.Str::lower(Str::random(24)));

    $this->info('Purchase ID: '.$id);
    $this->line('Put this line in .env: DIGITAL_GIFT_PURCHASE_ID_'.strtoupper($code).'='.$id);
})->purpose('デジタルギフトの購入IDを作る');

// 承認済みでまだ発行できていないデジタルギフトの申請を、発行のキューに入れ直す（デポジット不足・先方のメンテナンス・通信断などのやり直し）
Artisan::command('digital-gift:issue-pending', function () {
    $ids = WithdrawalRequest::query()
        ->where('status', WithdrawalRequest::STATUS_APPROVED)
        ->whereIn('exchange_method', ExchangeMethod::DIGITAL_GIFT_CODES)
        ->whereNull('gift_url')
        ->orderBy('id')
        ->pluck('id');

    foreach ($ids as $id) {
        IssueDigitalGift::dispatch($id);
    }

    $this->info('Queued: '.$ids->count());
})->purpose('発行できていないデジタルギフトの申請を発行のキューに入れ直す');

Schedule::command('digital-gift:issue-pending')->everyThirtyMinutes()->withoutOverlapping()->onOneServer();

// 公開前に、テストで入ったデータを消す（docs/server/README.md「公開前の DB リセット」）。
// 何も付けなければ件数を出すだけ。消すのは、.env の POIFO_RELEASE_RESET_ENABLED=true・--execute・「RESET」の入力がそろったときだけ
Artisan::command('release:reset-data {--execute : 実際に消す（付けなければ件数を出すだけ）}', function (ReleaseReset $reset) {
    $rows = fn (array $counts) => array_map(null, array_keys($counts), array_values($counts));

    $this->info('DELETE');
    $this->table(['table', 'rows'], $rows($reset->counts(ReleaseReset::DELETE)));
    $this->info('KEEP');
    $this->table(['table', 'rows'], $rows($reset->counts(ReleaseReset::KEEP)));

    if ($unknown = $reset->unknownTables()) {
        $this->error('STOP: unknown tables: '.implode(', ', $unknown));

        return 1;
    }

    if (! $this->option('execute')) {
        $this->info('DRY RUN: nothing was deleted.');

        return 0;
    }

    if (! config('poifo.release_reset_enabled')) {
        $this->error('STOP: POIFO_RELEASE_RESET_ENABLED is not true.');

        return 1;
    }

    if ($this->ask('Type RESET to delete') !== 'RESET') {
        $this->error('CANCELED: nothing was deleted.');

        return 1;
    }

    $deleted = $reset->run();
    $this->info('DONE: '.array_sum($deleted).' rows deleted.');

    return 0;
})->purpose('公開前に、テストで入った会員・成果・案件などのデータを消す');
