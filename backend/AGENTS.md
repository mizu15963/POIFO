# backend/ の作業ルール（AI エージェント・開発者共通）

POIFO（ポイフォ）のバックエンド。Laravel 13 / PHP 8.5 / MySQL 8.4。
API（`api.<domain>`）・ASP のポストバック受信（`api.<domain>/postback/`）・管理画面（`admin.<domain>`）を **1つの Laravel** で動かす。
全体の構成は [README.md](README.md) と [../docs/infra/README.md](../docs/infra/README.md) を先に読むこと。

## 絶対に守ること

- **このリポジトリは public。** 秘密の値（APIキー、LINE のチャネルシークレット、DB パスワード、ASP の送信元 IP、AWS アカウントID）をコード・テスト・ドキュメント・コミットメッセージに書かない。値は `.env`（コミットしない）と GitHub Secrets に置き、`.env.example` には空欄か例だけを書く。
- **ASP（GF Rewards）の資料は社外秘。** 原本や文面をリポジトリに貼らない。実装に必要な要点は [../docs/partners/gf-rewards/README.md](../docs/partners/gf-rewards/README.md) にある範囲で書く。
- **ポイントは台帳（`point_transactions`）で管理する。** 残高の列を作って直接増減しない。付与・取消・換金はすべて台帳の行の追加・状態変更で表す。残高は `status = confirmed` の合計、判定中は `pending` の合計。
- **会員の行は消さない。** 退会は `status = withdrawn`。LINE のユーザーIDは不正対策（再入会防止）のため退会後も残す。例外は公開前の `release:reset-data`（`ReleaseReset`）だけ。テーブルを足したら、消す・残すのどちらかの一覧に入れる。
- **ASP に渡す会員IDは `users.uid`（ULID）。** LINE のユーザーID や連番の `id` を外部に出さない。
- **口座番号は暗号化キャスト（`encrypted`）で保存する。** 同一口座の検知は `BankAccount::fingerprint()` で行い、平文で比較・ログ出力しない。
- **管理画面のルートは `routes/admin.php` だけに置く。** `viewer.host:admin` が付いたグループ以外に管理機能を足さない。管理者の操作（ポイント調整・換金承認・会員停止など）は `admin_audit_logs` に記録する。

## DB マイグレーション

`database/migrations/` は git で管理し、**新しいファイルを足していく**。main に入ったマイグレーションは、デプロイで本番 DB に実行済みになる（実行済みのものは二度と流れない）。

- **main に入ったマイグレーションは書き換えない・消さない・名前を変えない。** 書き換えても本番には反映されず、ローカルやテストの DB と本番の DB がずれる。直したいときは、直す内容の新しいファイルを足す（コメントだけの修正もしない）。
- マージ前の PR の中で、その PR が足したファイルを直すのはよい。
- 新しいファイルは `php artisan make:migration` で作る（ファイル名は `YYYY_MM_DD_NNNNNN_内容.php`）。既存のどのファイルよりも後の名前にする（実行順はファイル名の順）。
- `down()` を必ず書く（`migrate:rollback` で戻せるように）。列やテーブルの削除のように `down()` でもデータが戻らない変更は、PR の説明にそう書く。
- デプロイでは migrate の後に新しいコードへ切り替わるので、短い間だけ**古いコードが新しいテーブルで動く**。列・テーブルの削除や名前の変更は、それを使うコードを外したリリースを先に出してから、次のマイグレーションで行う。

## スケールアウト前提（API サーバを複数台に増やせること）

負荷が増えたら API サーバ（Lightsail）を手動で増やし、前段のロードバランサで振り分ける。どのサーバにリクエストが届いても同じ結果になるよう、**状態をサーバの中に持たない。**

- セッション・キャッシュ・キュー・ロック・試行回数制限は共有の DB に置く（`SESSION_DRIVER` / `CACHE_STORE` / `QUEUE_CONNECTION` は `database`。将来 Redis にしてもよいが、`file` / `array` にはしない）。
- メンテナンスモードは `APP_MAINTENANCE_DRIVER=cache`（全台に効く）。
- ファイルをサーバのディスクに保存しない。アップロード等が必要になったら S3 に置く（`Storage::disk('s3')`）。CSV のような出力はその場でストリームで返す。
- スケジュール実行は全台の cron から呼ばれるので、**`Schedule` に登録するタスクには必ず `->onOneServer()` を付ける**（テストで確認している）。重い処理はキューに回す。
- 同時に更新される可能性がある処理（ポイント・換金・成果通知）は、DB のトランザクションと `lockForUpdate()` で守る。PHP のメモリやローカルファイルでの排他に頼らない。
- `APP_KEY` は全台で同じ値にする（口座番号などの暗号化とセッションに使う。台ごとに違うと復号できない）。
- マイグレーションは同時に1台だけが実行する（`migrate --force --isolated`）。

## ホストでの振り分け

本番の Lightsail には CloudFront 経由でしか届かず、`Host` はオリジン名になる。閲覧者がアクセスしたホスト名は
CloudFront Function が付ける `x-poifo-viewer-host` ヘッダーで判断する（`App\Http\Middleware\RestrictViewerHost`）。

| ルートファイル | ホスト | ミドルウェア | 用途 |
|---|---|---|---|
| `routes/api.php` | api. | `api`（Sanctum の Cookie 認証） | 会員向け JSON API（`/v1/...`） |
| `routes/auth.php` | api. | `web` | LINE ログイン、案件への遷移（`/go/{id}`）、オファーウォールへの転送（`/go/offerwall`） |
| `routes/postback.php` | api. | `VerifyPostbackSource`（パスの秘密の文字列・送信元 IP） | ASP の成果通知（`/postback/{token}/...`） |
| `routes/admin.php` | admin. | `web`（Cookie は admin. 専用） | 管理画面 |
| `routes/debug.php` | api. | `web`（`POIFO_DEBUG_LOGIN_ENABLED=true` のときだけ読み込む） | デバッグ用ログイン（`/auth/debug/login`） |

新しいルートを足すときは、どのホストから届くべきかを決めてから該当ファイルに書く。`bootstrap/app.php` の振り分けを崩さない。

API 仕様書（`/docs/api`、Scramble）は管理画面（admin.）の中に置き、管理者のログイン後だけ見せる（`bootstrap/app.php` の `auth:admin` のグループ）。api. には出さない。
仕様書はコードから自動生成されるので、API を変えたらバリデーション（`$request->validate()`）と返却値の形を明示し、
`/docs/api` で意図どおりに載っているか確かめる。コントローラのメソッドの PHPDoc 1行目が各 API の説明になる。
仕様書には成果通知（`postback/`）も含めて全部載せる。そのため、管理者のログインを外さない。
書き出した OpenAPI（YAML）はリポジトリにコミットしない（public のため）。

デバッグ用ログイン（`DebugLoginController`）も同じフラグで有効になる。ログインできるのは `line_user_id` が `debug:` で始まる
デバッグ用の会員だけにし、実際の会員になりすませる機能（uid 指定など）は足さない。開発用の機能はすべて `routes/debug.php` に置く。

## ポストバック（成果通知）の決まりごと

- 受け口は ASP ごと。秘密の文字列と IP 許可リストも受け口ごと（`config/poifo.php` の `postback.sources`、ルートで `VerifyPostbackSource::class.':adtrack'`）。ある ASP の IP から別の ASP の受け口に届かないようにする。
- GF Rewards の応答は **HTTP 200 と本文 `0` / `1` / `2` だけ**（空白・改行・HTML なし）。AD.TRACK は 200（本文 `OK`）／必須項目の欠け・形式不正は 400。どちらも処理中の例外だけ 500（ASP がリトライする）。
- 受信口は「URL の秘密の文字列 → 送信元 IP（`VerifyPostbackSource`。API 用 CloudFront の Function でも受け口ごとに IP を確かめるが、未設定のこともあるので、アプリ側は外さない）→ hash（GF）／必須項目（AD.TRACK、署名がない）→ 案件情報との突き合わせ」の順に多重に確かめる。どれかを外さない。
- 送信元 IP は `App\Support\ClientIp` で取る（CloudFront Function が付ける `x-poifo-viewer-ip`）。`$request->ip()`（X-Forwarded-For の先頭）は偽装できるので、制限や回数制限のキーに使わない。
- GF Rewards は `hash`（HMAC-SHA256）を必ず検証する。比較は `hash_equals`。
- AD.TRACK（機能仕様 6.6）は署名がないので、`sad`（ポイフォの案件ID）の AD.TRACK 案件・`xad`（広告ID）・報酬額・1件の上限で突き合わせ、合わなければ保留。付与ポイントは `price` × インセンティブ率（`ManualCampaigns::pointsFor`、整数で計算）。
- afb（機能仕様 6.7）も署名がない。会員と案件は `paid`（uid＋ポイフォの案件ID）で決めるが、会員が書き換えられる値なので、必ず `adid` と案件の広告ID を照合する。報酬額の確認は `RewardCheck`、受信の流れは `RewardPostbackReceiver`（どちらも AD.TRACK と共通）。応答は AD.TRACK と同じ。
- 会員・案件・成果地点が見つからない、またはポイント数が案件APIの値と合わない通知は保留（`conversions.hold_reason`）にし、ポイントを確定しない。保留は自動で解除しない。
- 入口（`conversions.entry`）は通知の `media_session_1` で決める（`/go/{id}` は `list`、`/go/offerwall` は `ow` を付けて送る）。オファーウォール経由は率が違うので、案件APIの額を `POIFO_INCENTIVE_RATE_OFFERWALL` ÷ `POIFO_INCENTIVE_RATE_LIST` で直して比べる（定額は ±1P まで一致、定率は上限も同じ比）。取り込んでいない案件は入口に関係なく保留。値がない・知らない値は案件一覧として突き合わせる（安全側）。
- 拒否・保留・処理失敗・大量受信は `AdminAlerter` で管理者にメールする（キューで送る。本文に秘密の値や口座番号を入れない）。
- `cv_id` で重複を弾く。状態は「未承認 → 承認 / 否認」だけ。確定後の変更は受け付けず、前回と同じ応答を返す。確定後に違う状態（承認 ⇔ 否認）が届いたら台帳は変えずに `conversions.conflict_status` に記録し、管理者に知らせる（機能仕様 6.5）。
- 成果と台帳への反映（重複・状態遷移・保留・紹介報酬・お知らせメール・保留の解除）は ASP 共通の `ConversionLedger`。ASP ごとの処理（`GfRewards\PostbackHandler`・`AdTrack\KickbackHandler`）は項目の読み取りと案件情報との突き合わせだけを持つ。
- 受信の流れ（確認 → 処理 → 受信ログ → 管理者メール）は `PostbackReceiver`（GF）・`KickbackReceiver`（AD.TRACK）にまとめてある。管理画面の「処理失敗」の再処理も `postback_logs.provider` で選んで同じ流れを通すので、受信の確認や通知を足すときはここに書く。AD.TRACK は受信ログのパラメータに URL の末尾を `_kind` として残す。
- 受信したリクエストは結果にかかわらず `postback_logs` に残す。
- 10秒でタイムアウトされるので、重い処理（通知送信など）は同期で行わずキューに回す。
- 会員への成果のお知らせメール（機能仕様 6.4）は `SendConversionNotice` ジョブだけで送る（コミット後にキュー）。二度送らないための `conversions.notified_status` はこのジョブだけが書く。成果の状態を変える処理（保留の解除など）を足したら、`ConversionLedger::queueNotice()` を通す。
- 会員本人の操作以外でポイント・状態を変える処理を足したら、同じトランザクションの中で `MemberNoticeService` の個別のお知らせも送る（機能仕様 11.1.1）。`member_notices` の行はここだけで作り、必ず本人（`user_id`）で絞って返す。紹介した友達の名前・案件や、運営内のメモ（却下の理由など）を本文に入れない。
- 管理画面で登録する案件（AD.TRACK・自社。機能仕様 4.9）は `ManualCampaigns`（1件ずつ）・`CampaignCsv`（CSV）だけで作る・変える。会員に見せるポイントは報酬額 × インセンティブ率で `max_points`・`conversion_actions` に入れ、表示設定（非表示・おすすめ・特集の印・並び順・紹介報酬）は変えない。インセンティブ率は案件ごとの `campaigns.incentive_rate`、空なら ASP 共通（`config/poifo.php` の `providers`）。

## 換金と管理画面の決まりごと

- 換金の状態は `WithdrawalService` だけで変える（申請 → 承認 → 完了、却下はポイントを戻す）。コントローラや画面から `status` を直接書き換えない。
- 交換先（いまはデジタルギフトで発行する `dg_bank`・`digital_gift`）は `config/poifo.php` の `exchange_methods` に交換先ごとの条件を持つ。申請・審査・却下・台帳の流れは `WithdrawalService` で共通にし、交換先ごとに違う部分（受け取り情報の控えなど）は `App\Services\Exchange\ExchangeMethodHandler` の実装に置く。交換先コードは申請に保存するので、変えない・使い回さない。受け取り情報が要る交換先を足すときは、その交換先専用のテーブルを作る（口座のテーブル `bank_accounts` は 2026-12-22 に削除した）。
- 申請には申請時点のレート・手数料・受け取り情報（`recipient_snapshot`、暗号化）を保存する。
- 個人情報を出す画面・CSV は管理画面（admin.）だけ。出力したら操作ログに残す。
- 会員の更新系 API（特にお金に関わるもの）には会員単位の回数制限（`AppServiceProvider::configureRateLimiting`）を付ける。
- 会員の状態（有効・停止・退会）は `MemberService` だけで変える。停止・退会した会員のセッションは `EnsureMemberIsActive` が次の API 呼び出しで切る。
- イベントの参加は `event_participants`（イベントと会員の組で1行）で判定し、状態は `EventParticipationService` だけで変える。上限人数はイベントの行を `lockForUpdate()` してから数える。参加ポイントは `point_transactions.event_participant_id`（unique）で1回だけ付与する。参加URL（`join_url`、Zoom・Google Meet）は参加した会員にだけ、開催当日（開始日の0時、`Event::joinUrlOpensAt()`）から返す。イベント画像は `EventImageStore` でフロントの S3 バケットの `media/` に置く（サーバのディスクに置かない）。
- 友達紹介の報酬は `ReferralService` だけで付ける・状態を変える。紹介報酬の台帳の行（`referral` / `referral_initial`）は友達の成果の台帳の行と同じ状態にそろえ（`ConversionLedger` が成果を処理したトランザクションの中で `syncForConversion()` を呼ぶ）、確定・否認になったものは変えない。同じ成果からは `referral_rewards` の `conversion_id` + `type`（unique）で1回だけ。ランクと初回特典の数字は DB（`referral_ranks` / `referral_settings`、管理画面 A17）に持ち、config に書かない。紹介した友達の名前や使った案件を会員向け API に返さない。
- 会員のメールアドレス（連絡用。ログインには使わない）は `EmailVerificationService` だけで登録・確認・消去する。`users.email` には確認済みのアドレスだけを入れ、確認待ちは `email_verifications`（トークンは SHA-256 だけ保存）。メールアドレスが未登録（確認待ちもない）の会員は `/go/{id}` で初回登録（フロント `/welcome/`）へ移し、換金の申請には確認済みを必要にする（`WithdrawalService`）。確認前のアドレスに連絡を送らない。
- ポイントの有効期限（最後に確定ポイントを獲得した日から180日、機能仕様 5.3）は `users.last_point_earned_at` で持ち、`PointTransaction` の `saved` イベント（`PointExpiry::recordEarned`）で進める。付与・確定する場所を足しても台帳の行を Eloquent で保存すれば延びるので、クエリビルダーの `update()` で確定にしない。失効は `points:expire`（毎日）で、台帳に `expiry` の行を足す。
- 利用規約への同意は `users.terms_agreed_at` / `terms_version`。版（`config/poifo.php` の `terms_version`）を上げると全員が次のログインで S27 に戻る。案件に進めるかは `User::needsWelcome()`（メールアドレス未登録 または 規約に未同意）で判定する。
- 案件を会員に出すところは `Campaign::listed()` を使う（招待URL限定の案件は入らない）。1件を開くところ（詳細・`/go/{id}`）だけ `Campaign::viewable(招待URLのトークン)`。`available()` は限定の案件も含むので、会員向けの一覧に使わない。招待URLの発行・停止は `CampaignInvites` だけで行う（機能仕様 4.11、2027-01-02 yamada さん）。
- サイト内で達成が分かる自社案件（機能仕様 4.10）のポイントは `OwnCampaignRewards` だけで付ける。達成した時点で案件が掲載中（`Campaign::listed()`）のときだけ付け、`point_transactions.reward_key`（unique）で1人1回にする。種類を足すときは `TRIGGERS` に足す（2026-12-29 yamada さん「案件として出している時だけ」）。
- お問い合わせ（機能仕様 11.2）は `ContactService` で送り、DB に保存しない。運営宛て（`CONTACT_TO_ADDRESS`）は同期で送って失敗を画面に返し、送った人への受付の知らせはキューで送る。受付の知らせには入力内容を載せない（任意のアドレスに送れるので迷惑メールの中継になる）。本文はログに出さない。
- 機能の仕様は [../docs/specs/functional-spec.md](../docs/specs/functional-spec.md)、画面（管理画面を含む）は [../docs/specs/screen-spec.md](../docs/specs/screen-spec.md)、テーブル定義は [../docs/specs/database.md](../docs/specs/database.md)。仕様やマイグレーションを変えたらこれらの文書も直す（管理画面の仕様 wiki にもそのまま出る。見出しを変えたらリンク切れを `SpecWikiTest` で確かめる）。
- 管理者のログインは「パスワード → 二要素認証」が両方通ってから `Auth::guard('admin')->login()` する。途中の状態でログイン扱いにしない。

## 会員に見せる言葉

メール・個別のお知らせ・API のメッセージの呼び方は、[../frontend/AGENTS.md](../frontend/AGENTS.md)「会員に見せる言葉」の表にそろえる（例: 「マイページ」と書き、「ポイント通帳」とは書かない）。

## コーディング

- 日本語でコメントを書く（なぜそうするかを書く。コードを読めば分かることは書かない）。
- コントローラは薄く、業務ロジックは `app/Services/` に置く。
- 外部 API（LINE・GF Rewards）は `Http` ファサードで呼び、テストでは `Http::fake()` を使う。実際の外部サービスにテストから接続しない。
- 日時はアプリのタイムゾーン（`Asia/Tokyo`）で保存する。ASP から来た日時はオフセット付きで解釈してから変換する。
- 金額・ポイントは整数で扱う（浮動小数で計算しない）。
- マイグレーションは追加のみ。マージ済みのマイグレーションは書き換えず、新しいファイルで変更する。

## 決め事を書き込む

作業の中で決め事（呼び方・仕様・運用・作り方のルール）ができたら、口頭や PR の説明だけで終わらせず、**同じ PR でリポジトリの文書に書き込む**（2026-12-26 yamada さん）。

- 作業のルール・呼び方 → この AGENTS.md（frontend / backend の両方に関わるものは両方から分かるようにする）
- 機能・画面の仕様 → `docs/specs/`、使い方・構成 → README
- 決めた日と決めた人を添える。前の決め事を変えたときは、古い記述が残っていないかリポジトリ全体を検索して一緒に直す
- public リポジトリなので、秘密の値・取引先の社外秘の内容は書かない

## 確認方法

変更したら必ず実行し、両方通ってからコミットする。

```sh
composer install
php artisan test          # テストは SQLite のメモリDB で動く（phpunit.xml）
./vendor/bin/pint --test  # コード整形のチェック（直すときは ./vendor/bin/pint）
```

- 新しい機能には Feature テストを書く。api. / admin. のどちらのホストで届くかもテストする（`tests/TestCase.php` の `asApiHost()` / `asAdminHost()`）。
- ポイント・換金に関わる変更は、二重付与・状態の逆戻り・退会者の扱いをテストで確かめる。
