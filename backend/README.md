# POIFO バックエンド

ポイフォの API・ASP 成果通知（ポストバック）の受信・管理画面。Laravel 13 / PHP 8.5 / MySQL 8.4。
作業ルールは [AGENTS.md](AGENTS.md)（Claude Code は [CLAUDE.md](CLAUDE.md) から読み込む）。

## 本番の構成

```text
閲覧者 ─ https://<domain>        ─ CloudFront ─ S3（frontend/ の静的サイト）
       ─ https://api.<domain>    ┐
       ─ https://admin.<domain>  ┴ CloudFront＋WAF（api. 用と admin. 用で1つずつ）─ Lightsail（nginx＋PHP-FPM＋この Laravel）─ Lightsail マネージドDB（MySQL）
GF Rewards ─ https://api.<domain>/postback/<秘密の文字列>/gf-rewards（送信元 IP はアプリで制限）
```

- api. と admin. は同じ Laravel。閲覧者のホスト名（CloudFront が付ける `x-poifo-viewer-host`）でルートを分ける
- DB は Lightsail マネージドDB（MySQL・標準プラン）。アプリ用 Lightsail とは別。TLS で接続する（`MYSQL_ATTR_SSL_CA`）
- インフラの作り方は [../docs/infra/README.md](../docs/infra/README.md)

## 機能と API（いまある分）

機能の仕様: [../docs/specs/functional-spec.md](../docs/specs/functional-spec.md)、画面の仕様: [../docs/specs/screen-spec.md](../docs/specs/screen-spec.md)

| メソッド・パス | ホスト | 認証 | 内容 |
|---|---|---|---|
| `GET /auth/line/redirect` | api. | — | LINE ログインへ（会員登録も兼ねる） |
| `GET /auth/line/callback` | api. | — | LINE から戻る → フロントの `/auth/complete/` か `/auth/error/?reason=...` へ |
| `GET /go/{campaign}` | api. | 会員 | 計測リンクに会員ID（`uid`）を付けて案件へリダイレクト。未ログインはフロントの `/login/` へ |
| `GET /sanctum/csrf-cookie` | api. | — | POST の前に呼んで CSRF トークンの Cookie を受け取る |
| `GET /v1/campaigns` | api. | — | 掲載中の案件一覧（`?featured=1`、`?category=`、`?per_page=`） |
| `GET /v1/campaigns/{id}` | api. | — | 案件詳細（成果地点ごとのポイント） |
| `GET /v1/events` | api. | — | イベント一覧（`?upcoming=1`、`?limit=`） |
| `GET /v1/campaign-categories` | api. | — | 掲載中の案件のカテゴリと件数（一覧のタブ用） |
| `GET /v1/events/{id}` | api. | — | イベント詳細（残りの枠、ログイン中なら自分の参加状況。参加URL（Zoom・Google Meet）は参加した会員にだけ、開催当日から返す） |
| `POST/DELETE /v1/events/{id}/participation` | api. | 会員 | イベントに参加・参加を取り消す（開始前だけ。上限人数まで） |
| `GET /v1/news` / `GET /v1/news/{id}` | api. | — | お知らせの一覧（`?important=1`）・詳細 |
| `GET /v1/me` | api. | 会員 | 会員ID・表示名・登録日・ポイント（利用可能／判定中）・お知らせの未読の数・公式LINE の友だち追加URL |
| `GET /v1/me/points` | api. | 会員 | ポイント履歴 |
| `GET /v1/me/clicks` | api. | 会員 | 案件の利用履歴（直近90日） |
| `POST /v1/me/news/seen` | api. | 会員 | お知らせ一覧を開いた（未読の数を0にする） |
| `GET /v1/me/notices` / `GET /v1/me/notices/{id}` | api. | 会員 | 自分宛ての個別のお知らせの一覧・詳細 |
| `POST /v1/me/notices/seen` | api. | 会員 | 個別のお知らせを既読にする（`up_to_id` まで） |
| `GET /v1/me/favorites`、`PUT/DELETE /v1/me/favorites/{campaign}` | api. | 会員 | お気に入りの一覧・登録・解除（1人200件まで） |
| `POST /v1/logout` | api. | 会員 | ログアウト |
| `POST /v1/me/leave` | api. | 会員 | 退会（`agree` が必要。手続き中の換金申請があるとできない） |
| `GET/POST /v1/me/withdrawals` | api. | 会員 | 換金申請の履歴（利用可能ポイントつき）・申請（`points` と交換先コード `method` が必須） |
| `GET/POST /postback/{token}/gf-rewards` | api. | パスの文字列・送信元IP・hash | GF Rewards の成果通知。本文 `0`/`1`/`2` を返す（下の「成果通知の受信」） |
| `GET /login` → `/two-factor/challenge` | admin. | — | 管理者ログイン（パスワード → 認証アプリの6桁コード）。初回は `/two-factor/setup` で登録 |
| `GET /` | admin. | 管理者 | ホーム（未確認・発行待ちの件数） |
| `GET /withdrawals` | admin. | 管理者 | 換金申請の一覧（申請月・状態・交換先で絞り込み、ギフトの発行エラー） |
| `POST /withdrawals/bulk` | admin. | 管理者 | 選んだ申請を承認（ギフトを自動で発行）／却下（ポイントを戻す） |
| `/members` | admin. | 管理者 | 会員の検索・詳細・停止／再開・ポイントの手動調整 |
| `/campaigns` | admin. | 管理者 | 案件の表示設定（非表示・おすすめ・並び順）、お気に入り数 |
| `/news` | admin. | 管理者 | お知らせの登録・編集・削除（下書きのみ） |
| `/member-notices` | admin. | 管理者 | 個別のお知らせの送信・一覧・取り消し |
| `/events` | admin. | 管理者 | イベントの登録・編集、参加者一覧（参加済み／不参加を付けて参加ポイントを付与）・CSV |
| `/postbacks` / `/conversions/held` | admin. | 管理者 | 成果通知の受信ログ、保留した成果の確認・解除 |
| `GET /up` | どちらも | — | ヘルスチェック |

スケジューラ: `gf:sync-campaigns`（15分ごと。GF Rewards 案件連携API → `campaigns`。API は1時間60回まで）

### データ（主なテーブル）

カラムまで含めた定義は [../docs/specs/database.md](../docs/specs/database.md)。テーブルを変えたらそちらも直す。

| テーブル | 内容 |
|---|---|
| `users` | 会員。LINE のユーザーIDと、ASP に渡す `uid`（ULID）。退会しても行は残す |
| `campaigns` / `campaign_clicks` | 案件のキャッシュ（運営の表示設定つき）とクリック記録 |
| `postback_logs` / `conversions` | 成果通知の受信ログ（拒否したものも全件）と、cv_id ごとの成果（未承認／承認／否認、保留の理由） |
| `point_transactions` | ポイント台帳（判定中・確定・否認）。残高は確定分の合計 |
| `withdrawal_requests` | 換金申請（申請時点の交換先・レート・受け取り情報の控え、ギフトの発行結果） |
| `events` / `event_participants` | イベント（みんなでポイ活）と参加（イベントと会員の組で1行。参加したかどうかはこの表で判定） |
| `admins` / `admin_audit_logs` | 管理者（2FA 用の列あり）と操作ログ |

### 成果通知の受信（お金に直結するので多重に確かめる）

上から順に確かめ、どこかで通らなければポイントを確定しない。

受け口は ASP ごと。AD.TRACK（`/postback/<秘密の文字列>/adtrack/{auto|pending|approved|rejected}`、機能仕様 6.6）、afb（`/postback/<afb 用の秘密の文字列>/afb`、機能仕様 6.7）と、
提携終了した GF Rewards（`/postback/<秘密の文字列>/gf-rewards`。IP 許可リストを空にして全て拒否）。

1. CloudFront（API 用の Function）: 受け口ごとの許可 IP（GitHub Secret `POSTBACK_SOURCE_CIDRS`）以外は 404 でアプリに届かせない。ここで止めた分は受信ログに残らない（未設定なら素通しで、3 だけになる）。WAF は全体のレート制限とコアルールだけ
2. URL の秘密の文字列（`POIFO_POSTBACK_PATH_TOKEN`、afb は `POIFO_AFB_POSTBACK_PATH_TOKEN`）。違えば 404。値はアプリの `.env` だけに置き、ASP に URL ごと伝える
3. 送信元 IP（受け口ごと。`POIFO_ADTRACK_ALLOWED_IPS`・`POIFO_AFB_ALLOWED_IPS`・`POIFO_GF_REWARDS_ALLOWED_IPS`、CIDR 可）。IP は CloudFront Function が付ける `x-poifo-viewer-ip` から取る（`X-Forwarded-For` の先頭は偽装できるので使わない）。
   本番で許可リストが空なら全て拒否する
4. GF Rewards は `hash`（HMAC-SHA256）。AD.TRACK・afb は署名がないので、必須項目と形式（欠けたら 400）
5. 案件情報との突き合わせ（AD.TRACK は `sad`＝ポイフォの案件ID・`xad`＝広告ID・報酬額・1件の上限。機能仕様 6.6）。会員・案件・成果地点が見つからない、定額案件でポイント数が違う、定率案件で上限を超える場合は
   **保留**（`conversions.hold_reason`）にして、承認の通知が来ても判定中のままにする（ASP には `0`）。一度保留にしたら自動では解除しない

保留の確認と解除（管理画面ができるまではサーバでコマンドを使う）:

```sh
php artisan postback:held                                    # 保留中の成果の一覧
php artisan postback:release <ID> --by=<管理者のメールアドレス>  # 内容を確認して解除（承認済みなら通知ポイントで確定）。監査ログに残る
```

会員が見つからない・退会済みの成果は付与先がないので解除できない。

拒否・保留を含めて全件を `postback_logs` に残す。次の場合は `POIFO_ALERT_EMAILS` にメールで知らせる（同じ種類は10分に1通。送信はキュー）:
パスの文字列や送信元 IP の不一致、署名の不一致、保留、処理の失敗、1分間に `POIFO_POSTBACK_BURST_PER_MINUTE` 件を超える受信。

会員単位の回数制限: 会員 API 全体は1分120回、換金申請は1分3回・1日10回、案件への遷移（`/go/{id}`）は1分30回。
LINE ログインの入口（`/auth/line/*`）は IP（`x-poifo-viewer-ip`）ごとに5分50回（`AppServiceProvider`）。WAF は IP ごとの全体の制限だけなので、パスごとの制限はアプリで行う。

### 換金（デジタルギフト®で発行）

交換先は `config/poifo.php` の `exchange_methods` で交換先ごとに設定する（いまは `dg_bank`＝銀行振込・`digital_gift`＝デジタルギフト®。条件は `GET /v1/exchange-methods`）。どちらもデジタルギフト®の API でギフトを発行する（機能仕様 7.7）。人の手の銀行振込（`bank_transfer`）と振込先口座の登録は 2026-12-22 に削除した。

1. 会員が交換先と金額を選んで申請 → ポイントを台帳から引く（審査期間は交換先ごと、既定7日。そのあいだは承認できない）
2. 管理者が `admin.<domain>/withdrawals` で申請を確認し、承認する（不審なものは却下 → ポイントを会員に戻す）
3. 承認すると `digital-gift` キューのジョブがギフトを発行して「発行済み」にし、会員にURLをメールで送る（発行できないときは理由を一覧に出し、30分ごとにやり直す）

承認・却下・ログインは `admin_audit_logs` に記録する。
会員は frontend の `/mypage/withdraw/`（申請）と `/mypage/?tab=exchanges`（交換履歴・ギフトの受け取り）から使う。

### 管理者の追加

```sh
php artisan admin:create admin@example.com "山田"   # パスワードは対話で入力（12文字以上）
php artisan admin:reset-two-factor admin@example.com  # スマホ紛失などで二要素認証をやり直すとき
```

初回ログイン時に二要素認証（Google Authenticator などの認証アプリ）を登録する。登録しないとログインできない。

コマンドで作る人は「管理者」になる。2人目からは、管理者がヘッダーの「管理ユーザ」から追加・権限の変更（管理者／スタッフ）・停止・二要素認証のリセット・削除をできる（機能仕様 9.4）。

### ポイントの流れ

1. 会員が案件を押す → `/go/{id}` で計測リンクに `user_id=<uid>` を付けて遷移
2. GF Rewards が成果を通知（未承認）→ 台帳に **判定中** で記録（応答 `0`）
3. 承認の通知 → 同じ行を **確定** に（応答 `1`）。否認なら **否認**（応答 `0`）
4. 退会者の成果は記録だけして応答 `2`。登録のない会員IDは記録だけして応答 `0`

## ローカル開発

必要なもの: PHP 8.4 以上（テストの PHPUnit 13 が 8.4 を要求）、Composer、（MySQL を使うなら）Docker。

```sh
cd backend
composer setup              # composer install・.env 作成・APP_KEY 生成・マイグレーション
php artisan test
php artisan db:seed         # サンプルの案件・イベント・換金申請（任意）
composer dev                # http://localhost:8000
```

- 手早く試すなら `.env` を `DB_CONNECTION=sqlite` にして `DB_DATABASE` の行を消す（`database/database.sqlite` を使う）。本番に近づけるなら `docker compose up -d` で MySQL 8.4 を起動して `DB_CONNECTION=mysql`
- ローカルでは `POIFO_ALLOW_HOST_FALLBACK=true` にして、Host ヘッダーで api / admin を判定する。
  `http://api.localhost:8000` と `http://admin.localhost:8000` でそれぞれ開ける（`*.localhost` は多くの環境で 127.0.0.1 に解決される）
- フロント（`http://localhost:4321`）からの Cookie 認証のため、`SESSION_DOMAIN=localhost`・`SANCTUM_STATEFUL_DOMAINS=localhost:4321`
- LINE ログインを試すには LINE Developers でチャネルを作り、コールバックURLに `http://api.localhost:8000/auth/line/callback` を登録する

### API 仕様書（Swagger 相当）

管理画面（admin.）の中にあり、管理者のログイン（パスワード＋二要素認証）が済んだ人だけが見られる。管理画面のメニュー「API 仕様書」から開く。api. には出さない。
ルートやバリデーション・返却値から自動で作るので、手で書く仕様書はない（[Scramble](https://scramble.dedoc.co/)）。

- 画面: `http://admin.localhost:8000/docs/api`（Try It でその場で API を呼べる。送り先は api.（`APP_URL`））
- OpenAPI の JSON: `http://admin.localhost:8000/docs/api.json`
- 載せるのは会員 API（`/v1`）・LINE ログイン・案件遷移（`/go`）・成果通知（`/postback`）。管理画面（admin.）は載せない
- Try It から会員 API を Cookie 付きで呼べるよう、管理画面のオリジン（`POIFO_ADMIN_URL`。省略時 `https://<POIFO_ADMIN_HOST>`）を CORS と Sanctum の stateful に足している
- ログインが必要な API は、同じブラウザで先に会員としてログイン（LINE ログインかデバッグ用ログイン）しておけば Cookie で通る。POST/PUT は先に api. の `/sanctum/csrf-cookie` を開き、
  発行された `XSRF-TOKEN` Cookie の値（URL デコードしたもの）を Try It の `X-XSRF-TOKEN` 欄に入れる

### 仕様 wiki

管理画面のメニュー「仕様 wiki」（`/wiki`）で、`docs/specs/` の文書を章ごとに見る・検索する（`App\Services\Wiki\SpecWiki`）。ローカルではリポジトリの `docs/specs/` を直接読み、本番ではデプロイのときに `resources/specs/` に同梱したものを読む。
文書を足すときは `SpecWiki::DOCUMENTS` に加える。文書の間のリンク切れは `SpecWikiTest` で確かめる。

### デバッグ用ログイン（開発期間中だけ）

LINE を通さずに会員としてログインする。`POIFO_DEBUG_LOGIN_ENABLED=true` のときだけ使える（false なら 404）。

- ブラウザで `http://api.localhost:8000/auth/debug/login?user=tester` を開くと、ログインしてフロントの `/auth/complete/` に戻る
- `user`（英数字・`_`・`-`、32文字まで。省略時 `tester`）ごとにデバッグ用の会員を初回に作る。同じ `user` なら同じ会員
- デバッグ用の会員は `line_user_id` が `debug:` で始まる。実際の会員（LINE で登録した人）としてはログインできない
- 管理画面で停止・退会にした会員はログインできない（LINE ログインと同じ）。別の `user` 名を使えば新しい会員で試せる

## 本番の設定（サーバの `.env`）

`.env.example` との違いだけ。秘密の値はサーバの `.env` にだけ置く。

| 変数 | 値 |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL` | `https://api.<domain>` |
| `POIFO_API_HOST` / `POIFO_ADMIN_HOST` | `api.<domain>` / `admin.<domain>` |
| `POIFO_ALLOW_HOST_FALLBACK` | `false` |
| `POIFO_FRONT_URL` | `https://<domain>` |
| `POIFO_DEBUG_LOGIN_ENABLED` | `false`（開発期間中にデバッグ用ログインを使うときだけ `true`） |
| `DB_HOST` など | Lightsail マネージドDB のエンドポイント・ユーザー・パスワード |
| `MYSQL_ATTR_SSL_CA` | AWS の CA バンドル（`global-bundle.pem`）のパス |
| `SESSION_DOMAIN` | `.<domain>`（フロントと api. で Cookie を共有） |
| `SESSION_SECURE_COOKIE` | `true` |
| `SANCTUM_STATEFUL_DOMAINS` | `<domain>` |
| `LINE_LOGIN_*` | LINE ログインのチャネル。コールバックは `https://api.<domain>/auth/line/callback` |
| `LINE_OFFICIAL_FRIEND_URL` | 公式アカウントの友だち追加URL |
| `GF_REWARDS_API_KEY` / `GF_REWARDS_AD_CHANNEL_ID` | GF Rewards から受け取った値 |
| `GF_OFFERWALL_CONTENT_ID` | オファーウォールのコンテンツID（GF Rewards が発行する「本番用」）。空のあいだはオファーウォールへの転送 `https://api.<domain>/go/offerwall` が 404 |
| `POIFO_INCENTIVE_RATE_LIST` / `POIFO_INCENTIVE_RATE_OFFERWALL` | GF Rewards 側のインセンティブ率（%、既定 `60` / `80`）。オファーウォール経由の成果を案件APIの額と突き合わせる比に使う。GF 側を変えたら合わせる |
| `POIFO_POSTBACK_PATH_TOKEN` | 成果通知の URL に入れる推測されにくい文字列（例: `openssl rand -hex 24` の出力）。AD.TRACK には `https://api.<domain>/postback/<この値>/adtrack/auto` など4本を伝える（機能仕様 6.6） |
| `POIFO_AFB_POSTBACK_PATH_TOKEN` | afb の成果通知の URL に入れる文字列（afb 専用に新しく作る）。`https://api.<domain>/postback/<この値>/afb` を afb に伝える（機能仕様 6.7）。空なら受け付けない |
| `POIFO_AFB_ALLOWED_IPS` | afb の送信元 IP（カンマ区切り。通常の通知と再送の両方。値は ASP 資料を参照し、リポジトリには書かない） |
| `POIFO_AFB_INCENTIVE_RATE` / `POIFO_AFB_MAX_POINTS` | afb のインセンティブ率（%、既定 `60`）と1件の付与の上限（既定 `10000`） |
| `POIFO_ADTRACK_ALLOWED_IPS` | AD.TRACK の送信元 IP（カンマ区切り。値は ASP 資料を参照し、リポジトリには書かない） |
| `POIFO_GF_REWARDS_ALLOWED_IPS` | GF Rewards の送信元 IP。提携終了のため空（本番では全て拒否）。以前の `POIFO_POSTBACK_ALLOWED_IPS` は使わない |
| `POIFO_ADTRACK_INCENTIVE_RATE` / `POIFO_ADTRACK_MAX_POINTS` | AD.TRACK のインセンティブ率（%、既定 `60`）と1件の付与の上限（既定 `10000`）。率を変えたら `php artisan campaigns:recalculate-points` |
| `POIFO_CLIENT_IP_HEADER` / `POIFO_CLIENT_IP_FALLBACK` | `x-poifo-viewer-ip` / `false` |
| `POIFO_ALERT_EMAILS` | 異常を知らせる管理者のメールアドレス（カンマ区切り） |
| `MAIL_MAILER` / `MAIL_HOST` / `MAIL_PORT` | `smtp` / `email-smtp.ap-northeast-1.amazonaws.com` / `587`（Amazon SES 東京。Lightsail は 25番が塞がっているので使わない） |
| `MAIL_USERNAME` / `MAIL_PASSWORD` | SES 送信用 IAM ユーザー（`poifo-ses-sender`）のアクセスキー ID / そのシークレットキーから [`../deploy/backend/server/ses-smtp-password.py`](../deploy/backend/server/ses-smtp-password.py) で作った SMTP パスワード |
| `MEDIA_BUCKET` / `MEDIA_PUBLIC_URL` | イベント画像のアップロード先。フロントのバケット（`terraform output front_bucket`）/ `https://<domain>`。空ならアップロードできない（管理画面でサムネイル URL を直接入れる） |
| `MEDIA_AWS_ACCESS_KEY_ID` / `MEDIA_AWS_SECRET_ACCESS_KEY` | 画像アップロード用 IAM ユーザー（`poifo-media-uploader`、書けるのはフロントのバケットの `media/` だけ）のアクセスキー。IAM コンソールで発行する |
| `MAIL_FROM_ADDRESS` | SES で DKIM 認証したドメインのアドレス（例: `noreply@<domain>`）。当面は SES サンドボックスなので、`POIFO_ALERT_EMAILS` の宛先も SES で確認済みにしておく。会員への確認メール（機能仕様 3.5）はサンドボックス解除（本番利用の申請）まで届かない |

### メンテナンス

サイト全体を止めるメンテナンスは、CloudFront で行う（GitHub Variables の `MAINTENANCE_MODE`。手順は [../docs/server/README.md](../docs/server/README.md) の「メンテナンス」、仕様は機能仕様 9.5）。
事前の告知と直前の案件の停止は、管理画面の「メンテナンス予定」（`maintenance_schedules`、API `GET /v1/maintenance`）。
下の `artisan down` は、サーバ側だけで止めたいとき（データの手直しなど）に使う。

```sh
sudo -u www-data php /var/www/poifo/current/artisan down --secret=<推測されにくい文字列>   # 開始（どれか1台で実行すれば全台に効く）
sudo -u www-data php /var/www/poifo/current/artisan up                                     # 終了
```

- `APP_MAINTENANCE_DRIVER=cache`（共有 DB）なので、1台で実行すれば全台がメンテナンス中になる
- 会員向け API（`/v1/*`）は JSON の 503 を返し、フロントは `/maintenance/` に移る。LINE ログインなど HTML の画面と管理画面は `errors/503.blade.php`
- `--secret` を付けると、`https://admin.<domain>/<その文字列>` を一度開いたブラウザだけはメンテナンス中も通常どおり使える（作業後の確認用）。文字列はその場限りにして、どこにも保存しない
- `/v1/maintenance`（メンテナンスの予定）も通す。メンテナンス画面が終了予定時刻を読むため
- 成果通知（`/postback/`）はメンテナンス中も通常どおり受け付ける（`bootstrap/app.php` の `preventRequestsDuringMaintenance(except:)`。取りこぼすとポイントに直結するため）。DB を止める作業のときは処理中の例外で 500 になり、ASP の再送に任せる
- メンテナンスの状態は共有 DB のキャッシュに置いているので、DB 自体が止まっているときはメンテナンス画面ではなく 500 になる（フロントは CloudFront の 500 ページや「読み込めませんでした」の表示に任せる）

cron に `* * * * * cd /var/www/poifo/current && php artisan schedule:run >> /dev/null 2>&1` を入れる。
キューは当面 `database`（`php artisan queue:work` を systemd で常駐）。
どちらも設定ファイルを [../deploy/backend/server/](../deploy/backend/server/) に用意してある。

### API サーバを増やすとき（スケールアウト）

アプリはサーバ内に状態を持たない作りにしてある（セッション・キャッシュ・キュー・ロックは共有 DB、ファイルは保存しない）。負荷が増えたら手動で台数を増やし、ロードバランサで振り分ける。

1. 1台目と同じ手順でサーバを作る。デプロイエージェント・cron（`schedule:run`）・`queue:work` も同じ設定で入れる
2. `.env` は **`APP_KEY` を含めて全台同じ**にする（口座番号などの暗号化とセッションに使う。違うと復号できない）
3. cron と `queue:work` は全台で動かしてよい（スケジュールのタスクは `onOneServer()` で1台だけが実行する）
4. マイグレーションは同時に1台だけが実行するようにする（`php artisan migrate --force --isolated`。共有 DB のロックで2台目以降は待たずに抜ける）。マイグレーションの書き方のルール（適用済みのファイルは書き換えない等）は [AGENTS.md](AGENTS.md) の「DB マイグレーション」
5. ロードバランサを CloudFront と API サーバの間に入れ、`origin.<domain>` をロードバランサに向ける。オリジン確認ヘッダー（`X-Origin-Verify`）・`x-poifo-viewer-host`・`x-poifo-viewer-ip` はそのまま各サーバへ渡す
6. ログは各サーバの `storage/logs` に出る。台数が増えたら CloudWatch Logs などに集める

## デプロイ

main に `backend/` の変更が入ると、ワークフロー「デプロイ（バックエンド）」がテスト・ビルドしたリリースを S3 に置き、
サーバの deploy agent が取り込む（migrate・キャッシュ作成・切り替えまで自動）。サーバ上の配置は
`/var/www/poifo/current`（最新リリースへのリンク）、`.env` と `storage` は `/var/www/poifo/shared/`。
詳しくは [../docs/deploy/README.md](../docs/deploy/README.md)。

AD.TRACK のキックバック URL（`https://api.<domain>/postback/<POIFO_POSTBACK_PATH_TOKEN>/adtrack/{auto|pending|approved|rejected}` の4本）はセレスに伝えて登録してもらう
（`POIFO_POSTBACK_PATH_TOKEN` を変えたときも伝え直す）。

## まだやっていないこと

- 仕様のうち「仮」の部分は運営の確認で変わる可能性がある。まだ決まっていないことは [../docs/specs/functional-spec.md](../docs/specs/functional-spec.md) 14章
- ポイントの有効期限、会員へのお知らせ（メール・LINE 通知）
- サーバの初期設定手順（nginx・PHP のインストールなど。デプロイに必要な分は docs/deploy/README.md にある）
- GF Rewards に確認すること: 判定中（未承認）の通知への応答を `0` にしているが、それでよいか
