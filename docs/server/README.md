# API サーバの初期設定

Lightsail（Ubuntu 24.04）を作った直後に1回やる作業。スクリプト `deploy/backend/server/setup-server.sh` にまとめてあり、
**何度実行してもよい**（入っているものは飛ばし、設定ファイルは置き直す）。1台目・増やした台（スケールアウト）・入れ替えで作った新しい台、どれも同じ手順でよい。

前提: インフラの段階1の構築（[../infra/README.md](../infra/README.md) の5）が済んでいること。

## スクリプトがやること

| 項目 | 内容 |
|---|---|
| OS | タイムゾーン Asia/Tokyo、スワップ 2GB（1GB のサーバでメモリ不足で落ちないように）、セキュリティ更新の自動適用（unattended-upgrades。Ubuntu 公式に加えて ondrej/php の PPA も対象なので、PHP の修正も自動で入る） |
| PHP 8.5 | ondrej/php の PPA から php8.5-fpm と拡張（mbstring・intl・xml・curl・mysql・bcmath・zip。opcache は 8.5 から本体に組み込み）。1GB 向けの FPM 設定、opcache |
| nginx | 80番は常にアプリを動かす（LB は HTTP で届くため）。秘密ヘッダー `X-Origin-Verify` がなければ 403。例外は `/up`（LB のヘルスチェック）と Let's Encrypt の確認だけ。証明書があれば 443番も同じ設定で動かす |
| Let's Encrypt | `ISSUE_CERT=true` のとき `origin.<domain>` の証明書を取る。確認は DNS（Route 53 の TXT レコード）なので、固定 IP がまだ別のサーバを指していても取れる。更新は certbot の自動更新、更新後に nginx を読み直す |
| デプロイ | deploy agent（1分ごとにリリースを取りに行く）、キューのワーカー、Laravel のスケジューラ（cron）。仕組みは [../deploy/README.md](../deploy/README.md) |
| DB 接続 | マネージドDB に TLS で接続するための CA（`/etc/poifo/rds-global-bundle.pem`） |
| バックアップ | `/etc/poifo/backup.env` がある台だけ、毎日 3:30 に DB を暗号化して S3 へ（下の「DB のバックアップ」） |
| ログ | `/etc/poifo/log-agent.env` がある台だけ、Fluent Bit でログを CloudWatch Logs へ送る（下の「ログ（CloudWatch Logs）」） |

LB の有無で nginx の設定は変わらない。LB を入れるときにサーバ側の作業は要らない。

## 手順

### 1. スクリプトを実行する（1回目は雛形ができて止まる）

Lightsail コンソール → インスタンス → 「SSH を使用して接続」（または手元PCから SSH）。

```sh
sudo git clone https://github.com/mizu15963/POIFO.git /opt/poifo-src
sudo /opt/poifo-src/deploy/backend/server/setup-server.sh
```

パッケージを入れたあと、次の3つの雛形を作って「値を入れてからもう一度実行してください」で止まる。

| ファイル | 中身 |
|---|---|
| `/etc/poifo/server.env` | `ORIGIN_VERIFY_SECRET`（GitHub Secrets と同じ値）、`ORIGIN_HOST`（独自ドメインの段階で `origin.<domain>`）、`ISSUE_CERT` |
| `/etc/poifo/deploy-agent.env` | `poifo-deploy-agent` のアクセスキー、`DEPLOY_BUCKET`（app の output `deploy_bucket`）、`SERVER_NAME`（台ごとに別）、`MIGRATE`（**1台だけ true**） |
| `/var/www/poifo/shared/.env` | アプリの本番設定（項目は [../../backend/README.md](../../backend/README.md) の「本番の設定」）。`MYSQL_ATTR_SSL_CA=/etc/poifo/rds-global-bundle.pem`。**2台目以降は1台目と同じ内容**（`APP_KEY` を含む） |

アクセスキーは IAM コンソール → ユーザー → 該当ユーザー → セキュリティ認証情報 → アクセスキーを作成（「AWS の外部で実行されるアプリケーション」）。

### 2. DB のアプリ用ユーザーを作る（1回だけ。2台目以降は不要）

マスターユーザー（`dbadmin`）はアプリに使わない。データベース `poifo` の中だけ操作できるユーザー `poifo_app` を作る。

```sh
sudo /opt/poifo-src/deploy/backend/server/setup-db-user.sh <base の output db_endpoint>
# dbadmin のパスワード（DB_MASTER_PASSWORD）を聞かれる → DB_USERNAME / DB_PASSWORD が表示される
```

表示された値を `.env` の `DB_USERNAME` / `DB_PASSWORD` に入れる（この画面にしか出ない。パスワードマネージャーにも保存）。
何度実行してもよい。パスワードを作り直すときは `sudo RESET_PASSWORD=true …`（全台の `.env` を直す）。

### 3. もう一度スクリプトを実行する

```sh
sudo /opt/poifo-src/deploy/backend/server/setup-server.sh
```

### 4. 最初のデプロイ

Actions → **デプロイ（バックエンド）** → Run workflow。1〜2分で取り込まれる。
空の DB への初回の migrate もそのまま通る（`cache_locks` テーブルがまだ無いときは、deploy agent が `--isolated` なしで migrate し直す）。
サーバのメッセージは、ブラウザの SSH で文字化けしないよう英語で出る。
取り込んだあと、キューのワーカーを起動するためにもう一度スクリプトを実行する（`poifo-queue` が有効になる）。

確認:

```sh
curl -s -o /dev/null -w '%{http_code}\n' http://localhost/up                                   # 200
curl -s -o /dev/null -w '%{http_code}\n' http://localhost/v1/campaigns                          # 403（秘密ヘッダーなし）
```

### 5. 独自ドメインの段階になったら（1台目、LB なし）

インフラの段階2（[../infra/README.md](../infra/README.md) の6）が済んだら（Route 53 のゾーンと、deploy agent ユーザーの証明書用の権限ができる）、
`/etc/poifo/server.env` に `ORIGIN_HOST=origin.<domain>`、`ISSUE_CERT=true` を入れて、スクリプトを再実行する。証明書を取って 443番が動く。

LB を入れた後に足した台は、HTTPS を LB が終端するので `ISSUE_CERT=false` のままでよい。

## サーバの入れ替え（1台構成）

ミドルウェアの更新・OS の更新・サイズ変更は、動いているサーバを触らず、新しいサーバを作って固定 IP を移す。
CloudFront のオリジン（`origin.<domain>`）は固定 IP を指したままなので、DNS の切り替え待ちはない。並んで動くのは作業中だけ（1GB なら1時間あたり1円程度）。

1台目は「枠 a」（`poifo-api-a`）と「枠 b」（`poifo-api-b`）を持ち、固定 IP は Variables の `API_ACTIVE_SLOT` の枠に付く。以下は a から b へ入れ替える例（b から a のときは逆に読む）。

1. **新しいサーバを作る**: Variables の `API_STANDBY` を `true`（サイズを変えるなら `API_B_BUNDLE` も、例 `small_3_0`）にして **更新（Terraform）** を手動実行。
   `poifo-api-b` ができる（固定 IP はまだ a）。ジョブサマリーの outputs の `standby_instance` で確かめる
2. **新しいサーバを準備する**: `poifo-api-b` に SSH で入り、上の「手順」の1・3を行う（DB ユーザーは作らない）。
   - `/var/www/poifo/shared/.env` は a と同じ内容（a の `sudo cat` をコピー）
   - `/etc/poifo/server.env` も a と同じ（`ISSUE_CERT=true` なら、DNS で確認するのでこの時点で証明書を取れる）。ただし **`DIGITAL_GIFT_WORKER=false`**（固定 IP がまだ a なので、b からデジタルギフトを発行させない）
   - `/etc/poifo/deploy-agent.env` は `SERVER_NAME=api-b`、**`MIGRATE=false`**（migrate は a が行う）。a からコピーしてよい（`PHP_FPM_SERVICE` はスクリプトがそのサーバの PHP の版に書き換える）
   - Actions → **デプロイ（バックエンド）** を手動実行する（a が migrate し、b はそれを待ってから同じリリースに切り替える）。
     `curl -s -o /dev/null -w '%{http_code}\n' http://localhost/up` が 200 になり、`sudo journalctl -u poifo-deploy-agent` にエラーがないことを確かめる。
     準備中に b が古いデプロイを取り込もうとして `wait for the primary migrate` で失敗していても、この手動実行で取り込み直せる
     秘密ヘッダー付きで主な API を叩いて確かめてもよい（`curl -H "X-Origin-Verify: <値>" -H "x-poifo-viewer-host: api.<domain>" http://localhost/v1/campaigns`）
3. **固定 IP を移す**: `API_ACTIVE_SLOT` を `b` にして **更新（Terraform）** を手動実行。数秒〜数十秒で CloudFront からのリクエストが b に届く。
   サイトと管理画面で動作を確かめる。**問題があれば `API_ACTIVE_SLOT` を `a` に戻して更新するだけで元に戻る**
4. **役割を移す**: b の `deploy-agent.env` を `MIGRATE=true`（`SERVER_NAME` は `api-b` のままでよい）、a の deploy agent を止める（`sudo systemctl disable --now poifo-deploy-agent.timer poifo-queue poifo-queue-gift`）。
   デジタルギフトの発行も b に移す: b の `/etc/poifo/server.env` を `DIGITAL_GIFT_WORKER=true` にしてスクリプトを再実行する（固定 IP は同じなので先方への連絡は要らない）
   DB のバックアップをしているなら `backup.env` と `backup.pass` も b に移して、b でスクリプトを再実行する
   ログを送っているなら `log-agent.env` も b に置いて、b でスクリプトを再実行する（ストリームは b の `SERVER_NAME` で新しくできる）
5. **古いサーバを消す**: 数時間〜1日ようすを見てから、`API_STANDBY` を `false` にして **更新（Terraform）** を手動実行。`poifo-api-a` が消える。
   サイズを変えたなら、次の入れ替えに備えて `API_B_BUNDLE` はそのまま残す（a を作り直すときは `API_A_BUNDLE` を使う）
6. Lightsail のアラーム（下の「監視」）を b にも付ける

- 更新ワークフローは、固定 IP が付いているサーバを消す変更と、まだ無いサーバに固定 IP を移す変更を止める。手順1・3・5を1回の更新にまとめようとすると止まる
- cron（スケジューラ）とキューのワーカーは a・b の両方で動いても問題ない（スケジュールは1台だけが実行する作り）
- デプロイは a・b の両方が取り込む。デプロイのワークフローは `API_SERVER_COUNT` 台分の結果がそろえば終わる

## メンテナンス（サイトを止める作業）

DB のプラン変更・MySQL のメジャー更新など、サイトを止める作業のときに使う（機能仕様 9.5）。台数の増減・入れ替えは止めずにできる（上の「サーバの入れ替え」）。

1. **予定を登録する（3日前まで）**: 管理画面 →「メンテナンス予定」で、開始・終了予定・案件を止める時刻（例: 開始の30分前）を登録する。
   サイトの全ページの上部に予定が出る。あわせて「お知らせ」に記事を登録し、公式 LINE でも告知する。時間帯は成果の少ない深夜（例 2:00〜5:00）
2. **案件が止まる**: 案件を止める時刻になると、自動で案件詳細のボタンと広告への移動が止まる（操作は要らない）
3. **メンテナンスを始める**: GitHub の Settings → Secrets and variables → Actions → Variables で `MAINTENANCE_MODE` を `true` にする（初回は New repository variable で作る）。
   Actions → **更新（Terraform）** を main で手動実行し、plan で CloudFront Function の変更だけなのを確かめて apply。数分で、サイトを開くとメンテナンス画面になる
4. **作業する**。作業後、管理画面（`admin.` はメンテナンス中も開ける）で動作を確かめる
5. **メンテナンスを終える**: `MAINTENANCE_MODE` を `false` にして、同じく **更新（Terraform）** を apply。予定は終了予定を過ぎると自動で消える（早く終わったら管理画面で取り消す）
6. **成果の抜けを確かめる**: 管理画面の「成果通知の受信ログ」で、止めていた時間に処理失敗がないか見る

効いているかの確認（PowerShell）:

```powershell
curl.exe -sI https://poifo.com/
curl.exe -sI https://api.poifo.com/v1/campaigns
```

メンテナンス中は、1行目が `HTTP/1.1 302` で `location: /maintenance/?back=...`、2行目が `HTTP/1.1 503` になる。終えたあとは、それぞれ `200` に戻る。

- サーバだけで止めたいとき（データの手直しなど）は、今までどおり `artisan down` も使える（[../../backend/README.md](../../backend/README.md) の「メンテナンス」）
- CloudFront で止めている間も、サーバの定期処理・キューは動き続ける

## スクリプトや設定を更新したとき

```sh
sudo git -C /opt/poifo-src pull
sudo /opt/poifo-src/deploy/backend/server/setup-server.sh
```

`server.env` を直したとき（秘密ヘッダーの値の変更など）も、再実行すれば nginx の設定が作り直される。nginx の設定ファイルは手で直さない。

## デジタルギフトの発行（1台目だけ）

換金の交換先（銀行振込・デジタルギフト）は、デジタルギフトの API でギフトを発行する（機能仕様 7.7）。先方は送信元 IP（IPv4）を制限しているので、**固定 IP を付けた1台目だけ**が発行のキュー（`digital-gift`）を処理する。

1. `/etc/poifo/server.env` に `DIGITAL_GIFT_WORKER=true` を入れてスクリプトを再実行する（`poifo-queue-gift` が動く）。2台目以降と入れ替え中の待機側は `false`
2. `/var/www/poifo/shared/.env` に接続情報（`DIGITAL_GIFT_BASE_URL`・`DIGITAL_GIFT_ACCESS_KEY`・`DIGITAL_GIFT_SECRET`）を入れ、デプロイ後に疎通を確かめる: `sudo -u www-data php /var/www/poifo/current/artisan digital-gift:brands`
3. 交換先ごとに購入 ID を作る: `sudo -u www-data php /var/www/poifo/current/artisan digital-gift:create-purchase dg_bank`（`digital_gift` も）。出た行を `.env` に入れ、`sudo -u www-data php /var/www/poifo/current/artisan config:cache`・`sudo systemctl reload php8.5-fpm`・`sudo -u www-data php /var/www/poifo/current/artisan queue:restart` を実行すると会員サイトに交換先が出る（PHP-FPM はデプロイのとき以外ファイルを読み直さないので、`.env` を変えたら reload が要る）
4. 本番に切り替えるときは、先に固定 IP を先方に登録してもらう（1週間ほど）。`timedatectl` で `System clock synchronized: yes` を確かめる（ワンタイムパスワードは時刻がずれると通らない）

発行できないときは管理画面の申請一覧に理由が出て、管理者にメールが届く。承認済みのまま30分ごとにやり直す。

## DB のバックアップ

マネージドDB の自動バックアップ（毎日、7日分）とは別に、AWS の外でも戻せる形で、暗号化したダンプを S3（`poifo-backup-<アカウントID>`、30日で自動削除）に置く。
**1台だけ**（通常は `MIGRATE=true` の台）で設定する。

```sh
sudo install -m 600 /opt/poifo-src/deploy/backend/server/backup.env.example /etc/poifo/backup.env
sudo nano /etc/poifo/backup.env          # poifo-backup-writer のアクセスキー、BACKUP_BUCKET（base の output backup_bucket）
openssl rand -hex 32 | sudo tee /etc/poifo/backup.pass >/dev/null && sudo chmod 600 /etc/poifo/backup.pass
sudo cat /etc/poifo/backup.pass          # パスワードマネージャーに保存（無くすと戻せない）
sudo /opt/poifo-src/deploy/backend/server/setup-server.sh   # cron が入る
sudo /usr/local/bin/poifo-db-backup      # 1回試す。ログは /var/log/poifo-db-backup.log
```

- `poifo-backup-writer` は置くことしかできない（読めない・消せない）。サーバが乗っ取られてもバックアップは消されない
- 戻すとき: 管理者で S3 からダウンロード → `openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass file:backup.pass -in <ファイル> | gunzip > dump.sql` → `mysql` で流し込む

## 公開前の DB リセット

テストで入ったデータを、公開の直前に1回だけ消す。**公開後は使わない。**

- 消す: 会員、成果、成果通知の受信ログ、ポイント、ポイント交換の申請、案件（特集の印・お気に入り・クリックを含む）、イベントと参加、お知らせ、紹介報酬、メンテナンス予定、操作ログ、セッション、キュー、キャッシュ
- 残す: 管理ユーザ（二要素認証も）、カテゴリと対応表、友達紹介のランクと設定
- S3 に置いたイベント画像は消えない

1. 必要な案件は、先に管理画面から CSV で書き出しておく（取り込み直すときは「ポイフォ案件ID」の列を空にする）
2. Lightsail のコンソールで DB の手動スナップショットを取る
3. 件数だけを確かめる（何も消えない）: `sudo -u www-data php /var/www/poifo/current/artisan release:reset-data`
4. `/var/www/poifo/shared/.env` に `POIFO_RELEASE_RESET_ENABLED=true` を入れ、`sudo -u www-data php /var/www/poifo/current/artisan config:cache`
5. 消す: `sudo -u www-data php /var/www/poifo/current/artisan release:reset-data --execute`。`RESET` と入力すると消える。`DONE` と出れば完了（途中で失敗したら何も消えない）
6. `.env` を `POIFO_RELEASE_RESET_ENABLED=false` に戻し、もう一度 `config:cache`
7. 管理画面にログインし直し（全員ログアウトになる）、案件・イベント・お知らせを登録する

## ログ（CloudWatch Logs）

サーバのログを CloudWatch Logs（東京）にもためる。サーバが壊れても、入れ替えても、後から調べられる。サーバのローカルのログもこれまで通り残る。
送るのは Fluent Bit（メモリ 20MB 程度、上限 150MB）。ロググループは Terraform（`terraform/app/logs.tf`）が作り、**90日**で自動削除される（`log_retention_days`）。

| ロググループ | 中身 |
|---|---|
| `/poifo/app` | Laravel（`/var/www/poifo/shared/storage/logs/laravel-日付.log`）。スタックトレースは1件にまとまる |
| `/poifo/nginx-access` | nginx のアクセスログ |
| `/poifo/nginx-error` | nginx のエラーログ |
| `/poifo/php-fpm` | PHP-FPM（`/var/log/php8.5-fpm.log`） |
| `/poifo/queue` | キューのワーカー（`poifo-queue`・`poifo-queue-gift`。どちらかは `SYSTEMD_UNIT` で分かる） |
| `/poifo/deploy` | deploy agent（`poifo-deploy-agent`） |
| `/poifo/db-backup` | DB のバックアップ（`/var/log/poifo-db-backup.log`） |

ログストリームは台の名前（`deploy-agent.env` の `SERVER_NAME`）。台を増やしても入れ替えても、同じロググループに台ごとに分かれて入る。
送り始めるのは設定した時点から（それより前のログは送らない）。

設定（**全台**。入れ替えで作った新しい台にも）:

1. IAM コンソール → ユーザー → `poifo-log-agent`（app の output `log_agent_user`）→ セキュリティ認証情報 → アクセスキーを作成（「AWS の外部で実行されるアプリケーション」）。
   このキーは次の手順でサーバの `/etc/poifo/log-agent.env` に入れるだけで、ほかでは使わない（台を増やしたら同じキーを使ってよい。保管はパスワードマネージャー）
2. サーバで:
   ```sh
   sudo install -m 600 /opt/poifo-src/deploy/backend/server/log-agent.env.example /etc/poifo/log-agent.env
   sudo vim /etc/poifo/log-agent.env          # AWS_ACCESS_KEY_ID と AWS_SECRET_ACCESS_KEY
   sudo /opt/poifo-src/deploy/backend/server/setup-server.sh   # Fluent Bit が入って動き出す
   systemctl is-active fluent-bit             # active
   ```
3. CloudWatch コンソール（東京）→ ロググループ → `/poifo/nginx-access` などに台の名前のストリームができ、数秒でログが入る

見方: ロググループを開いて「ログイベントを検索」、または「Logs Insights」で複数のグループをまとめて検索できる（Insights はスキャンした量で課金。期間を絞る）。

- `poifo-log-agent` は `/poifo/*` に書くことしかできない（読めない・消せない）
- 費用: 取り込み 約 $0.76/GB・保管 約 $0.033/GB・月。毎月 5GB までは無料枠。今の規模では月 1GB 未満の見込み
- 送れない間（ネットワークの不調など）はディスク（`/var/lib/fluent-bit/buffer`、最大 200MB）にためて後で送る
- 止めるとき: `sudo rm /etc/poifo/log-agent.env` → スクリプトを再実行（Fluent Bit が止まる）
- ログには会員の IP アドレスやエラーの中身が入る。CloudWatch を見られるのはこの AWS アカウントの管理者だけ

## 監視（Lightsail のアラーム。コンソールで設定）

メールアドレスは個人情報なので Terraform（公開される Actions ログ）では扱わず、コンソールで設定する。

1. Lightsail コンソール → アカウント → 通知の連絡先 → メールアドレスを追加し、届いたメールで確認する（yamada さん・クライアント）
2. インスタンス `poifo-api-a`（台ごと。入れ替えたら新しいサーバにも）→ メトリクス →「アラームを追加」
   - CPU 使用率: 5分平均が 80% 以上を 2回続けたら
   - ステータスチェックの失敗: 1以上を 2回続けたら
   - バースト容量（CPU クレジット）: 残り 20% 以下（1GB プランはバースト型。使い切ると遅くなる）
3. データベース `poifo-db` → メトリクス → CPU 使用率 80% 以上、空きストレージ 2GB 以下
4. LB を入れたら、LB の「正常でないホスト数」1以上

アプリの異常（成果通知の拒否・保留など）はアプリが SES でメールする（[../infra/README.md](../infra/README.md) の「通知メール」）。

## うまくいかない時

| 症状 | 原因と対処 |
|---|---|
| 「Ubuntu 24.04 向けです」 | インスタンスのブループリントが違う。Terraform の既定（`ubuntu_24_04`）で作り直す |
| 「証明書を取れませんでした」 | 段階2の apply 前（Route 53 のゾーンや証明書用の権限がない）、またはネームサーバの委任が未反映。LB ありなら証明書は要らない（`ISSUE_CERT=false`） |
| `systemctl is-active fluent-bit` が active でない | `journalctl -u fluent-bit -n 50`。`AccessDenied` はアクセスキーの間違いか、Terraform の apply 前（ロググループがない）。`ResourceNotFoundException` もロググループがない |
| `/up` が 502 | まだデプロイしていない、または PHP-FPM が止まっている（`systemctl status php8.5-fpm`） |
| 何でも 403 | 秘密ヘッダーの値が GitHub Secrets と違う。`/etc/poifo/server.env` を直して再実行し、**更新（Terraform）** で CloudFront 側も同じ値か確認 |
| DB に繋がらない | `.env` の `MYSQL_ATTR_SSL_CA` と `DB_HOST`。アプリ用ユーザーは TLS 必須（`REQUIRE SSL`） |
| `Cannot connect to MySQL using SSL`（`/up` は 200 なのに管理画面も API も 500） | 設定のキャッシュを別の版の PHP で作った。`Pdo\Mysql::ATTR_SSL_CA` などはキャッシュに数値で入り、その数値が PHP の版で違う（8.4 と 8.5 で1ずれる）。FPM と同じ版で `sudo -u www-data php8.5 /var/www/poifo/current/artisan config:cache` → `sudo systemctl reload php8.5-fpm` → `sudo systemctl restart poifo-queue`。PHP の版を変えるときは `setup-server.sh` がキャッシュを作り直す |
| `Host '...' is blocked because of many connection errors` | DB への接続の失敗が続き、DB がそのサーバを締め出した。先に失敗の原因（上の行など）を直してから、Lightsail コンソールで DB を再起動すると外れる。2026-12-20 に DB の `max_connect_errors` を 100000 に上げた（Terraform の管理外） |
| `cannot read s3://.../latest.json` と `403` | `/etc/poifo/deploy-agent.env` のアクセスキー（IAM ユーザー `poifo-deploy-agent`）か `DEPLOY_BUCKET` が違う。`no release yet` はまだ一度もデプロイしていないだけ（正常） |
| `failed at "..."` | 失敗した段階の名前。詳細は `sudo journalctl -u poifo-deploy-agent`。直したあと同じデプロイを取り込み直すときは `sudo rm /var/www/poifo/.last_deploy_id` → `sudo /usr/local/bin/poifo-deploy-agent`（一度試したデプロイは自動では再試行しない） |
