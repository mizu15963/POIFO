<?php

use App\Services\Exchange\BankTransferHandler;
use App\Services\Exchange\DigitalGiftBankHandler;
use App\Services\Exchange\DigitalGiftGiftHandler;

// POIFO 固有の設定。値は .env で与える（秘密の値はコミットしない）。
return [

    // 閲覧者がアクセスしたホスト名で api / admin を振り分ける。
    // 本番では CloudFront Function が x-poifo-viewer-host ヘッダーに入れて渡す（偽装不可）。
    'hosts' => [
        'api' => env('POIFO_API_HOST', 'api.localhost'),
        'admin' => env('POIFO_ADMIN_HOST', 'admin.localhost'),
        // ヘッダーがないとき Host ヘッダーで代用するか（ローカル開発用。本番は false）
        'allow_host_header_fallback' => (bool) env('POIFO_ALLOW_HOST_FALLBACK', false),
    ],

    // 送信元 IP の取り方（App\Support\ClientIp）。X-Forwarded-For の先頭は偽装できるので使わない
    'client_ip' => [
        // API 用の CloudFront Function が event.viewer.ip を必ず上書きで付けるヘッダー
        'header' => env('POIFO_CLIENT_IP_HEADER', 'x-poifo-viewer-ip'),
        // ヘッダーがないとき接続元の IP で代用するか（ローカル開発用。本番は false）
        'allow_remote_addr_fallback' => (bool) env('POIFO_CLIENT_IP_FALLBACK', false),
    ],

    // ASP からの成果通知（お金に直結するので、CloudFront の Function に加えてアプリでも多重に確かめる）
    'postback' => [
        // 受け口（ASP）ごとの秘密の文字列と送信元 IP（VerifyPostbackSource）。
        // - path_token: 受信 URL に入れる推測されにくい文字列（https://api.<domain>/postback/<これ>/<受け口>）。空なら受け付けない
        // - allowed_ips: 送信元として許可する IP（カンマ区切り、CIDR 可）。空なら本番では全て拒否、本番以外では確認しない
        // AD.TRACK は今の POIFO_POSTBACK_PATH_TOKEN を使う（GF Rewards には渡していない。2026-12-17 yamada）。次の ASP からは ASP ごとに新しく作る
        'sources' => [
            // GF Rewards は 2026-12-04 に提携終了。IP 許可リストを空にして全て拒否させる（以前の POIFO_POSTBACK_ALLOWED_IPS は使わない）
            'gf_rewards' => [
                'path_token' => (string) env('POIFO_POSTBACK_PATH_TOKEN', ''),
                'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('POIFO_GF_REWARDS_ALLOWED_IPS', ''))))),
            ],
            'adtrack' => [
                'path_token' => (string) env('POIFO_POSTBACK_PATH_TOKEN', ''),
                'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('POIFO_ADTRACK_ALLOWED_IPS', ''))))),
            ],
            // afb は通常の通知と再送で送信元 IP が違う。両方を入れる
            'afb' => [
                'path_token' => (string) env('POIFO_AFB_POSTBACK_PATH_TOKEN', ''),
                'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('POIFO_AFB_ALLOWED_IPS', ''))))),
            ],
        ],
        // 1分間にこの件数を超えて届いたら管理者に知らせる
        'burst_per_minute' => (int) env('POIFO_POSTBACK_BURST_PER_MINUTE', 30),
    ],

    // 異常（署名の不一致・未知の案件・大量受信など）を知らせる管理者のメールアドレス（カンマ区切り）
    'alert_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('POIFO_ALERT_EMAILS', ''))))),
    // 同じ種類の通知は、この秒数のあいだ1通にまとめる（全台で共有のキャッシュで判定）
    'alert_interval_seconds' => (int) env('POIFO_ALERT_INTERVAL_SECONDS', 600),

    // 利用規約・プライバシーポリシーの版（機能仕様 3.5）。規約を変えて同意を取り直すときに上げると、次のログインで S27 に同意だけが出る
    'terms_version' => '1.0',

    // お問い合わせフォーム（機能仕様 11.2）。送られた内容はこのアドレスにメールで届ける（DB には保存しない）
    'contact' => [
        'to_address' => trim((string) env('CONTACT_TO_ADDRESS', '')),
        // 同じ IP から1時間に送れる回数
        'per_hour' => 5,
    ],

    // デバッグ用ログイン（/auth/debug/login）を出すか。開発の確認中だけ true にする。本番は必ず false
    'debug_login_enabled' => (bool) env('POIFO_DEBUG_LOGIN_ENABLED', false),

    // フロント（Astro 静的サイト）の URL。ログイン後のリダイレクト先などに使う
    'front_url' => rtrim(env('POIFO_FRONT_URL', 'http://localhost:4321'), '/'),

    'line' => [
        'channel_id' => env('LINE_LOGIN_CHANNEL_ID'),
        'channel_secret' => env('LINE_LOGIN_CHANNEL_SECRET'),
        'redirect_uri' => env('LINE_LOGIN_REDIRECT_URI'),
        // ログイン画面で公式アカウントの友だち追加を表示する（normal / aggressive / 空で表示しない）
        'bot_prompt' => env('LINE_LOGIN_BOT_PROMPT', 'normal'),
        // 公式アカウントの友だち追加URL（登録完了画面・マイページに出す）
        'official_friend_url' => env('LINE_OFFICIAL_FRIEND_URL'),
        'authorize_url' => 'https://access.line.me/oauth2/v2.1/authorize',
        'token_url' => 'https://api.line.me/oauth2/v2.1/token',
        'verify_url' => 'https://api.line.me/oauth2/v2.1/verify',
    ],

    /*
     * 管理画面で登録する案件の ASP（機能仕様 4.9・5.4）。キーは campaigns.provider の値で、変えない。
     * - incentive_rate: インセンティブ率（%）。報酬額（AD.TRACK はキックバックの price）に掛けて、切り捨てたものを付与ポイントにする
     * - link_params: /go/ で計測リンクに付けるもの（adtrack = suid・sad、afb = paid、none = 付けない）
     * GF Rewards（gf_rewards）は案件連携 API で取り込むので、ここには入れない
     */
    'providers' => [
        'adtrack' => [
            'name' => 'AD.TRACK',
            // 仮の値（機能仕様 14章 #30）。変えたら php artisan campaigns:recalculate-points で案件のポイントを計算し直す
            'incentive_rate' => (float) env('POIFO_ADTRACK_INCENTIVE_RATE', 60),
            'link_params' => 'adtrack',
            'requires_external_id' => true,
        ],
        'afb' => [
            'name' => 'afb',
            // 仮の値（機能仕様 14章 #37）。変えたら php artisan campaigns:recalculate-points
            'incentive_rate' => (float) env('POIFO_AFB_INCENTIVE_RATE', 60),
            'link_params' => 'afb',
            'requires_external_id' => true,
        ],
        'own' => [
            'name' => '自社',
            // 報酬額の欄に会員に付けるポイントをそのまま入れる
            'incentive_rate' => 100.0,
            'link_params' => 'none',
            'requires_external_id' => false,
        ],
    ],

    // AD.TRACK のキックバック（機能仕様 6.6）
    'adtrack' => [
        // 1件の付与の上限。超えたら保留（amount_over_cap）。仮の値（機能仕様 14章 #32）。0 なら確かめない
        'max_points_per_conversion' => (int) env('POIFO_ADTRACK_MAX_POINTS', 10000),
    ],

    // afb のリアルタイムポストバック（機能仕様 6.7）
    'afb' => [
        // 1件の付与の上限。超えたら保留（amount_over_cap）。仮の値（機能仕様 14章 #37）。0 なら確かめない
        'max_points_per_conversion' => (int) env('POIFO_AFB_MAX_POINTS', 10000),
    ],

    'gf_rewards' => [
        // 案件連携API・ポストバックのハッシュ検証の両方に使う（同じキー）
        'api_key' => env('GF_REWARDS_API_KEY'),
        'ad_channel_id' => env('GF_REWARDS_AD_CHANNEL_ID'),
        'campaigns_url' => env('GF_REWARDS_CAMPAIGNS_URL', 'https://api.gf-rewards.com/media/v1/campaigns'),
        // オファーウォール（機能仕様 4.8）。画面は GF Rewards のサイトを使い、/go/offerwall から転送する。
        // コンテンツIDは GF Rewards が発行する「本番用」。空なら /go/offerwall は 404
        'offerwall_content_id' => (string) env('GF_OFFERWALL_CONTENT_ID', ''),
        'offerwall_url' => env('GF_OFFERWALL_URL', 'https://ow-gf-rewards.com'),
        // GF Rewards 側で設定しているインセンティブ率（%）。付与には使わず（通知の額をそのまま使う）、
        // オファーウォール経由の成果を案件連携APIの額と突き合わせる比にだけ使う。GF 側を変えたらこちらも合わせる
        'incentive_rate_list' => (int) env('POIFO_INCENTIVE_RATE_LIST', 60),
        'incentive_rate_offerwall' => (int) env('POIFO_INCENTIVE_RATE_OFFERWALL', 80),
    ],

    /*
     * ポイントの交換先（docs/specs/functional-spec.md 7章）。キーが交換先コードで、申請に保存するので変えない・使い回さない。
     * 交換先ごとに条件を持ち、ほかの交換先の条件には影響しない。条件を変えても、変える前に出た申請には影響しない
     * （申請した時点のレート・手数料・受け取り情報を申請に保存する）。
     *
     * - status: open（受付中）／ suspended（一覧には出すが申請できない）／ hidden（出さない・申請できない）
     * - fee: type が none（なし）／ fixed（1回 amount_yen 円）／ percent（交換額の percent %、円未満切り捨て）
     * - handler: 交換先ごとの処理（受け取り情報の控えなど）。App\Services\Exchange\ExchangeMethodHandler を実装する
     */
    /*
     * デジタルギフト（パートナー企業専用API）。換金の交換先として使う予定（機能仕様 7 章）。
     * base_url はデモ https://demo.digital-gift.jp/api/partner、本番 https://digital-gift.jp/api/partner。
     * 本番は送信元IP（1台目の固定IP、IPv4）を先方に登録したサーバからだけ呼べる
     */
    'digital_gift' => [
        'base_url' => env('DIGITAL_GIFT_BASE_URL'),
        'access_key' => env('DIGITAL_GIFT_ACCESS_KEY'),
        'secret' => env('DIGITAL_GIFT_SECRET'),
        // 共通鍵の形式。base32（TOTP の一般的な形式）か raw（文字列をそのまま鍵にする）
        'secret_encoding' => env('DIGITAL_GIFT_SECRET_ENCODING', 'base32'),
        // ギフト購入APIは先方の処理に最大55秒ほどかかるので、それより長くする（キューのジョブの制限時間 85 秒より短く）
        'timeout' => (int) env('DIGITAL_GIFT_TIMEOUT', 60),
        // 購入IDを作るとき（digital-gift:create-purchase）に入れる、ギフトの名前と送付者名（各128文字まで）
        'gift_name' => env('DIGITAL_GIFT_GIFT_NAME', 'ポイフォ ポイント交換'),
        'issuer' => env('DIGITAL_GIFT_ISSUER', 'ポイフォ運営事務局'),
        // 交換先ごとに購入IDに入れる受取先（GET /brands のコード。php artisan digital-gift:brands で一覧）。2026-12-17 yamada:
        // デジタルギフトは PayPal を外し、銀行振込・セブン銀行ATM を入れた12種類（金額によって選べない受取先は、先方の受け取り画面に出ない）
        'brands' => [
            'dg_bank' => explode(',', (string) env('DIGITAL_GIFT_BRANDS_DG_BANK', 'allbank')),
            'digital_gift' => explode(',', (string) env('DIGITAL_GIFT_BRANDS_DIGITAL_GIFT', 'amazon,paypay,rakuten_stock,dpoint,nttcs_ponta,vpoint,aupay,nttcs_waon_point,google,apple,allbank,sevenbank')),
        ],
    ],

    'exchange_methods' => [
        'bank_transfer' => [
            'name' => '銀行振込（手作業）',
            // ポイント履歴に「ポイント交換（銀行振込）」と出す名前
            'short_name' => '銀行振込',
            'description' => '登録した口座（ご本人名義の国内の口座）に、毎月末締めで翌月末から5営業日以内にお振込みします。',
            // 交換先一覧の分け方（現金・ギフト券・電子マネーなど）と、受け取りまでの目安
            'category' => '現金',
            'delivery_note' => '毎月末締め、翌月末から5営業日以内に振込',
            'icon' => null,
            // 人の手で月1回振り込む方式。デジタルギフトの銀行振込（dg_bank）に置き換えたので、会員サイトには出さない（2026-12-17 yamada）。
            // 管理画面の申請一覧・CSV は当面残す
            'status' => env('POIFO_EXCHANGE_BANK_TRANSFER_STATUS', 'hidden'),
            'sort' => 1,
            // 環境変数の名前は交換先を分ける前のまま（既存の .env をそのまま使う）
            'min_points' => (int) env('POIFO_MIN_WITHDRAWAL_POINTS', 1000),
            'step_points' => 1,
            // 1回の上限（利用規約13条。2026-12-01）
            'max_points' => (int) env('POIFO_MAX_WITHDRAWAL_POINTS', 100000),
            // 1ポイント = 何円か
            'yen_per_point' => (float) env('POIFO_YEN_PER_POINT', 1),
            'fee' => ['type' => 'none'],
            // 申請から承認できるまでの審査期間（日）
            'review_days' => (int) env('POIFO_WITHDRAWAL_REVIEW_DAYS', 7),
            'handler' => BankTransferHandler::class,
        ],

        // デジタルギフトで発行する交換先（機能仕様 7.7）。購入ID（php artisan digital-gift:create-purchase <コード> で作る）が
        // 未設定なら会員サイトに出さない。額面を変えたら購入IDを作り直して入れ替える（購入IDの額面は後から変えられない）
        'dg_bank' => [
            'name' => '銀行振込',
            'short_name' => '銀行振込',
            'description' => 'お届けするデジタルギフト®のURLから、ご本人名義の口座を入力して受け取ります。手数料は無料です。',
            'category' => '現金',
            'delivery_note' => '審査のあと、受け取り用のURLをメールでお届け',
            'icon' => null,
            'logo' => null,
            'status' => env('POIFO_EXCHANGE_DG_BANK_STATUS') ?: (env('DIGITAL_GIFT_PURCHASE_ID_DG_BANK') ? 'open' : 'hidden'),
            'sort' => 1,
            // 1,000〜30,000円の1,000円単位（2026-12-17 クライアント。銀行振込は1,000円から受け取れると先方に確認済み、yamada）
            'denominations' => env('POIFO_EXCHANGE_DG_BANK_DENOMINATIONS', '1000-30000/1000'),
            // 額面がある交換先は、いちばん小さい額面が最低ポイントになる（この値は使わない）
            'min_points' => 1000,
            'step_points' => 1,
            'max_points' => null,
            'yen_per_point' => 1,
            // 手数料は運営負担（2026-12-16 yamada）
            'fee' => ['type' => 'none'],
            'review_days' => (int) env('POIFO_EXCHANGE_DG_BANK_REVIEW_DAYS', 7),
            'purchase_id' => env('DIGITAL_GIFT_PURCHASE_ID_DG_BANK'),
            'handler' => DigitalGiftBankHandler::class,
        ],
        'digital_gift' => [
            // 「デジタルギフト」は株式会社リアルワールドの商標。文字で書くときは必ず®を付ける（レギュレーション）
            'name' => 'デジタルギフト®',
            'short_name' => 'デジタルギフト®',
            'description' => 'Amazonギフトカード・PayPayマネーライト・各種ポイントなどから、受け取るときに選べます（金額によっては選べない受取先があります）。手数料は無料です。',
            'category' => 'ギフト券・ポイント',
            'delivery_note' => '審査のあと、受け取り用のURLをメールでお届け',
            'icon' => null,
            // 専用の商標ロゴ（2026-12-21 受領のレクタングル版、frontend/public/images/exchange/digital-gift.png）。
            // 使い方はデジタルギフト社のレギュレーション（デジタルでは高さ40px以上・周りに余白・変形や縁取りをしない）。原本は共有フォルダ partners/digital-gift/logo/
            'logo' => env('POIFO_EXCHANGE_DIGITAL_GIFT_LOGO') ?: '/images/exchange/digital-gift.png',
            'status' => env('POIFO_EXCHANGE_DIGITAL_GIFT_STATUS') ?: (env('DIGITAL_GIFT_PURCHASE_ID_DIGITAL_GIFT') ? 'open' : 'hidden'),
            'sort' => 2,
            // 500円単位で10,000円まで（2026-12-17 クライアント）。「500-10000/500」は 500 から 10000 まで 500 刻みの20件
            'denominations' => env('POIFO_EXCHANGE_DIGITAL_GIFT_DENOMINATIONS', '500-10000/500'),
            'min_points' => 500,
            'step_points' => 1,
            'max_points' => null,
            'yen_per_point' => 1,
            'fee' => ['type' => 'none'],
            'review_days' => (int) env('POIFO_EXCHANGE_DIGITAL_GIFT_REVIEW_DAYS', 7),
            'purchase_id' => env('DIGITAL_GIFT_PURCHASE_ID_DIGITAL_GIFT'),
            'handler' => DigitalGiftGiftHandler::class,
        ],
    ],

    /*
     * 管理画面でアップロードした画像（イベントのサムネイル）。フロントの S3 バケットの media/ に置き、
     * public_url（フロントの URL。例 https://poifo.com）の /media/... で配信する。空ならアップロードできない
     */
    'media' => [
        'public_url' => env('MEDIA_PUBLIC_URL'),
    ],

    /*
     * 外部監視の合図（App\Services\Monitoring\Heartbeat、機能仕様 11.3）。CloudWatch にカスタムメトリクスを送り、
     * terraform/app/monitoring.tf のアラームが途絶えたら管理者にメールする。
     * キーはイベント画像と同じ IAM ユーザー（<project>-media-uploader。Terraform で数値を送る権限だけ足してある）
     */
    'monitor' => [
        'enabled' => (bool) env('POIFO_MONITOR_ENABLED', env('APP_ENV') === 'production'),
        'namespace' => env('POIFO_MONITOR_NAMESPACE', 'poifo'),
        'region' => env('POIFO_MONITOR_REGION', env('MEDIA_AWS_REGION', 'ap-northeast-1')),
        'key' => env('POIFO_MONITOR_AWS_ACCESS_KEY_ID', env('MEDIA_AWS_ACCESS_KEY_ID')),
        'secret' => env('POIFO_MONITOR_AWS_SECRET_ACCESS_KEY', env('MEDIA_AWS_SECRET_ACCESS_KEY')),
        // デジタルギフトのキュー（digital-gift）も見るか。発行のワーカーを動かしていない間は false にする
        'gift_queue' => (bool) env('POIFO_MONITOR_GIFT_QUEUE', true),
    ],
];
