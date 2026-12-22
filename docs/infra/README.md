# AWS 環境の構築・更新・削除（Terraform＋GitHub Actions）

POIFO の AWS 環境は Terraform で定義し、GitHub Actions から構築・更新・削除する（AWS を変えるのは main での手動実行だけ）。
AWS の認証はアクセスキーを使わず OIDC（GitHub が発行する一時トークンで IAM ロールに入る）。
構成の考え方は [サーバ構成計画書](https://claude.ai/artifact/Li3ceqNda1GbgupeQTfVNZ) を参照。

> このリポジトリは public。アカウントID・IP アドレス・秘密の値はコミットせず、GitHub の Secrets / Variables に入れる。
> Actions のログとジョブサマリーは誰でも見られるので、ワークフローはアカウントIDを伏せ字にしている。

## 全体像

```text
.github/
  workflows/
    infra-build-destroy.yml  # 構築・削除（Terraform）: 手動実行。plan → apply / destroy
    infra-update.yml         # 更新（Terraform）: PR・main で plan、手動実行で apply
    oidc-whoami.yml          # 接続確認（OIDC whoami）: 何も作らない
  scripts/terraform.sh       # 両ワークフロー共通の実行スクリプト
  dependabot.yml             # アクションと provider の更新 PR（月1回）
terraform/
  bootstrap/  # 手元PCから apply（state 用 S3・OIDC・Actions 用ロール）。state は state バケットの bootstrap/
  base/       # 消すと困るもの: DB（Lightsail マネージドデータベース）、DB バックアップ用 S3、バックアップ送信用 IAM ユーザー、Route 53 ホストゾーン
  app/        # 本体: Lightsail、フロント用 S3＋CloudFront、（ドメイン設定後）証明書・API 用と管理画面用の CloudFront・WAF
```

| ワークフロー | いつ使う | 何をする |
|---|---|---|
| 構築・削除（Terraform） | 最初の構築、全部消すとき、作り直すとき | `plan` / `apply` / `destroy` を選んで手動実行。`all` は構築が base → app、削除が app → base |
| 更新（Terraform） | `terraform/` を変更したとき | PR と main へのマージでは plan だけ（差分をジョブサマリーに表示）。AWS に反映するのは手動実行（Run workflow）したとき |
| 接続確認（OIDC whoami） | 初回・ロールを変えたとき | OIDC で plan ロールに入れるかを確認 |

AWS に書き込むジョブ（apply / destroy）は、main で手動実行したときだけ動く（自動では動かない）。実行できるのはリポジトリに Write 権限がある人だけ。
GitHub の Environment `poifo-apply` / `poifo-deploy` は初回の実行で自動作成され、承認者やブランチ制限は付かない（管理者がいれば後から付けられる。下の「Environment」）。

**誤削除の防止**: plan / apply で、1台目の Lightsail インスタンス・固定IP・DB・ホストゾーン・バックアップ用バケットを
消す（作り直す）変更が含まれると止まる。これらを消せるのは「構築・削除」の `destroy` だけ。

| ロール | 使う場面 | 権限 |
|---|---|---|
| `poifo-gha-plan` | plan・whoami（main ブランチ、同じリポジトリからの PR） | ReadOnlyAccess |
| `poifo-gha-deploy` | アプリのデプロイ（Environment `poifo-deploy` のジョブだけ） | フロントの S3 同期・CloudFront のキャッシュ削除・バックエンドのリリース置き場への配置だけ（[../deploy/README.md](../deploy/README.md)） |
| `poifo-gha-apply` | apply・destroy（Environment `poifo-apply` のジョブだけ。ワークフロー側で main からの手動実行に限る） | Lightsail・CloudFront・WAF・ACM・Route 53・SES（東京と us-east-1 のみ）、`poifo-*` の S3 バケット、`poifo-*` の IAM ユーザー |

## 費用と片付け（先に読む）

| 段階 | 主な費用（月額・税別、1ドル=150円） |
|---|---|
| 段階1: ドメインなし | Lightsail 1GB $7（約1,050円）＋マネージドDB 標準 $15（約2,250円、自動バックアップ込み）＋自動スナップショット（数十円）＋S3 少額。フロントの CloudFront は従量課金だが常時無料枠内 |
| 段階2: ドメインあり（定額プラン加入前） | 上記＋Route 53 ホストゾーン $0.50＋WAF 従量（Web ACL 3つ $15＋ルール計6〜7個 $6〜7、時間割り） |
| 段階2: 定額プラン（Free）加入後 | WAF は定額プランに含まれて $0。合計は約3,400円 |

WAF の従量課金は時間割りなので、段階2の apply の後は早めに定額プランへ加入する（手順6）。

片付けの順番:
1. CloudFront の定額プランを解約する（加入中のディストリビューションは削除できない）
2. 「構築・削除」→ `destroy` / `app`（削除前に Lightsail の手動スナップショットを自動で取る）
3. 必要ならデータを退避してから、バックアップ用バケットの中身を空にし、IAM ユーザー `poifo-backup-writer` のアクセスキーを削除して、`destroy` / `base`（DB は最終スナップショット `poifo-db-final-<DB作成日時>` を残して消える）
4. 手元PCで `terraform/bootstrap` を `terraform destroy`。state を置いているバケット自体を消すので、先に state を手元に戻す（`ren backend.tf backend.tf.off` → `terraform init -migrate-state` → destroy）
5. Terraform 管理外のもの（サーバの削除前スナップショット、DB の最終スナップショット）を Lightsail コンソールで削除

## 0. 事前準備（リポジトリ管理者の作業）

**main ブランチを作り、デフォルトブランチにする。** 理由は2つ。
- 手動実行（workflow_dispatch）の「Run workflow」ボタンは、デフォルトブランチにあるワークフローにしか出ない
- plan ロールは `refs/heads/main` と PR からのトークンしか受け付けない

GitHub の画面で: Branches → New branch で `main` を作成 → Settings → General → Default branch を `main` に変更。

## 1. 手元PCの準備（Windows PowerShell）

AWS CLI・Terraform（1.10 以上）・GitHub CLI（gh）を入れる。

```powershell
winget install Amazon.AWSCLI
winget install Hashicorp.Terraform
winget install GitHub.cli
gh auth login
```

AWS には IAM Identity Center のユーザー（AdministratorAccess の権限セット）で入る。プロファイルは1回だけ作る。

```powershell
aws configure sso --profile poifo-admin   # クライアントのアカウントの SSO start URL とリージョン ap-northeast-1 を入力
$env:AWS_PROFILE = "poifo-admin"            # PowerShell を開くたびに
aws sso login --profile poifo-admin         # 期限切れのとき
aws sts get-caller-identity                 # AWSReservedSSO_AdministratorAccess_... なら OK
```

AWS アカウントはクライアントが払い出したもの（費用もクライアント負担）。別案件のプロファイルを流用せず、
apply の前に毎回 `aws sts get-caller-identity` の Account がクライアントのアカウントIDであることを確かめる。

📝 学習メモ: Identity Center のユーザーで入ると、アクセスキーを PC に置かずに済む（数時間で切れる一時的な認証情報）。

## 2. bootstrap を手元PCで apply（1回だけ）

GitHub のリポジトリIDを調べる。2026-07-15 以降に作ったリポジトリは、OIDC トークンの `sub` が ID 付き形式になる。

```powershell
gh api repos/<OWNER>/<REPO> --jq '{id, owner_id: .owner.id, created_at}'
```

bootstrap の state も、bootstrap が作る state バケット（`bootstrap/terraform.tfstate`）に置く。手元PCが壊れても困らず、ほかの人に引き継げる。
ただしバケットはまだ無いので、**初回だけ**は state を手元に置いて apply し、そのあとバケットへ移す。

```powershell
cd terraform/bootstrap
copy terraform.tfvars.example terraform.tfvars   # github_repo / github_owner_id / github_repo_id を埋める

# 1) 初回だけ: backend.tf を外して、手元の state で apply
ren backend.tf backend.tf.off
terraform init
terraform plan
terraform apply
$bucket = terraform output -raw tf_state_bucket

# 2) backend.tf を戻して、state をバケットへ移す（「Do you want to copy existing state…?」に yes）
ren backend.tf.off backend.tf
terraform init -migrate-state -backend-config="bucket=$bucket" -backend-config="region=ap-northeast-1"

# 3) 移ったことを確認してから、手元の state を消す
terraform plan            # No changes になれば OK
del terraform.tfstate, terraform.tfstate.backup
```

作られるもの: state 用バケット `poifo-tfstate-<アカウントID>`、OIDC プロバイダ、ロール `poifo-gha-plan`・`poifo-gha-apply`・`poifo-gha-deploy`。
費用はほぼ0円（S3 の数KB）。

- OIDC プロバイダはアカウントに1つだけ。同じアカウントに既にあれば `create_github_oidc_provider = false`
- **すでに手元の state で apply 済みの場合**は、上の 2) と 3) だけやる（`$bucket = terraform output -raw tf_state_bucket` は backend.tf を戻す前に）
- `terraform.tfvars` は .gitignore 済み。中身（リポジトリ名と ID）は秘密ではないので、引き継ぎのときは上の `gh api` で調べ直せる
- Actions の apply ロールは `bootstrap/` 配下を書き換えられない（読み取りは plan ロールもできる。state にアクセスキーなどの秘密は入っていない）

### サーバのログ（CloudWatch Logs）を入れるとき

app の apply で、ロググループ `/poifo/*`（90日で削除）と、書き込みだけできる IAM ユーザー `poifo-log-agent` ができる。
apply ロールに CloudWatch Logs の権限を足したので、**先に bootstrap を手元PCで再 apply**（下の「2回目以降」）してから、**更新（Terraform）** を main で実行する。
サーバ側の設定は [../server/README.md](../server/README.md) の「ログ（CloudWatch Logs）」。

### 外部監視（CloudWatch のアラーム）を入れるとき

app の apply で、SNS トピック `poifo-alarms` と、合図が途絶えたら知らせるアラーム（`poifo-heartbeat`・`poifo-queue-default`・`poifo-queue-gift`・`poifo-disk-free`）ができる。仕組みは機能仕様 11.3。

1. apply ロールに CloudWatch・SNS の権限を足したので、**先に bootstrap を手元PCで再 apply**（下の「2回目以降」）
2. **更新（Terraform）** を main で実行
3. AWS コンソールの SNS → トピック `poifo-alarms` → 「サブスクリプションの作成」で、プロトコル「Eメール」・エンドポイントに通知先のアドレスを入れる（アドレスは公開される Actions ログに出さないよう Terraform では扱わない）
4. 届いた確認メールの「Confirm subscription」を押す

デジタルギフトの発行ワーカーを動かしていない間は、Variable `MONITOR_GIFT_QUEUE` を `false` にして更新を実行し、サーバの `.env` に `POIFO_MONITOR_GIFT_QUEUE=false` を足す（`poifo-queue-gift` が鳴り続けないように）。

### 2回目以降・別のPCから（再 apply・引き継ぎ）

管理者のプロファイルで、バケット名を渡して init するだけ。state はバケットにあるので、どのPCからでも同じ結果になる。

```powershell
cd terraform/bootstrap
copy terraform.tfvars.example terraform.tfvars   # 初めてのPCなら埋める
terraform init -backend-config="bucket=poifo-tfstate-<アカウントID>" -backend-config="region=ap-northeast-1"
terraform apply
```

## 3. GitHub に登録

### Secrets と Variables

bootstrap の出力を Secrets に入れる（アカウントIDを含むので Variables ではなく Secrets）。
**パイプ（`|`）で渡さない**（Windows PowerShell は先頭に BOM を付け、`InvalidBucketName` などで失敗する）。

```powershell
gh secret set TF_STATE_BUCKET    --body (terraform output -raw tf_state_bucket)
gh secret set AWS_PLAN_ROLE_ARN  --body (terraform output -raw plan_role_arn)
gh secret set AWS_APPLY_ROLE_ARN --body (terraform output -raw apply_role_arn)
gh secret set AWS_DEPLOY_ROLE_ARN --body (terraform output -raw deploy_role_arn)   # アプリのデプロイ用
gh variable set PROJECT --body "poifo"
```

段階1で使うもの（`DB_MASTER_PASSWORD` は必須、ほかはなくても動く）:

| 名前 | 種類 | 値の例 | 用途 |
|---|---|---|---|
| `DB_MASTER_PASSWORD` | Secrets | 32文字のランダム値 | マネージドDB のマスターユーザー（`dbadmin`）のパスワード。16〜41文字（Lightsail の上限）、`/` `"` `@` は使えない。Laravel 用には権限を絞った別ユーザーを DB 内で作る |
| `SSH_PUBLIC_KEY` | Variables | `ssh-ed25519 AAAA... poifo` | Lightsail に入れる公開鍵。空なら Lightsail のデフォルト鍵。**サーバ作成時にしか反映されない** |
| `SSH_ALLOWED_CIDRS` | Secrets | `["203.0.113.10/32"]` | SSH を許可する運用者の IP。空でも Lightsail コンソールのブラウザ SSH は使える |
| `POSTBACK_SOURCE_CIDRS` | Secrets | `{"adtrack": ["<ASPの送信元IP>/32"]}` | 成果通知の受け口ごとの許可 IP。API 用 CloudFront が許可 IP 以外を 404 で返す。未登録なら CloudFront では止めない。下の「成果通知の受け口の IP 制限」 |
| `FRONT_BASIC_AUTH` | Secrets | `poifo:<16文字以上のランダム値>` | 公開前のあいだ、フロント（サイト本体）にかけるベーシック認証の「ID:パスワード」。空ならかけない。API（`api.`）と管理画面（`admin.`）にはかけない（成果通知・LINE ログインの戻り先が API のため）。下の「公開前のベーシック認証」 |

段階2（独自ドメイン）で使うもの:

| 名前 | 種類 | 値の例 | 用途 |
|---|---|---|---|
| `DOMAIN_NAME` | Variables | `example.jp` | サイトのドメイン。base がホストゾーンを作る |
| `ENABLE_CUSTOM_DOMAIN` | Variables | `true` | ネームサーバの委任が済んでから `true` にする |
| `ORIGIN_VERIFY_SECRET` | Secrets | 48文字のランダム値 | CloudFront → Lightsail の秘密ヘッダー。nginx にも同じ値を設定 |
| `ADMIN_ALLOWED_CIDRS` | Secrets | `["2001:db8:1:2::/64"]` | admin. を許可する IP（管理画面用 CloudFront の WAF）。IPv4 と IPv6 を混ぜて書ける。空なら IP 制限ルールなし。下の「管理画面の IP 制限」 |
| `WAF_COUNT_MODE` | Variables | `true` / `false` | AWS マネージドルールを検知のみにするか。既定 `true`。提携先とのテストで誤検知がないのを確かめてから `false`。管理画面（`poifo-admin`）はコアルールの `SizeRestrictions_BODY`（本文 8KB 超）が画像アップロードなどを止めるので、`false` にしてもこのルールだけは検知のみのまま（Terraform で固定）。`false` にする前に、WAF のサンプルリクエストで会員サイト・API に検知がないか確かめる |

リストの値（`["..."]`）は、Windows PowerShell から `gh` に渡すと `"` が消えることがあるので、
GitHub の画面（Settings → Secrets and variables → Actions）で貼り付けて登録する。

`ORIGIN_VERIFY_SECRET` の作り方（PowerShell）:

```powershell
$b = New-Object byte[] 24; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b)
$s = ($b | ForEach-Object { $_.ToString("x2") }) -join ""
gh secret set ORIGIN_VERIFY_SECRET --body $s
$s   # nginx の設定に使う。パスワードマネージャーに保存
```

`DB_MASTER_PASSWORD` は Lightsail の上限（41文字まで）に合わせて16バイト（32文字の16進）で作る:

```powershell
$b = New-Object byte[] 16; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b)
$p = ($b | ForEach-Object { $_.ToString("x2") }) -join ""
gh secret set DB_MASTER_PASSWORD --body $p
$p   # パスワードマネージャーに保存。Terraform の state（非公開の S3）にも残る
```

### DB のプランと MySQL バージョン（自動で確認）

base の plan / apply の前に、Actions が `db_bundle_id`（既定 `micro_2_0`、標準 $15）と `db_blueprint_id`（既定 `mysql_8_4`）が東京リージョンで使えるかを確かめる。
使えなければ plan の前に止まり、ジョブサマリーに使える ID の一覧が出るので、`terraform/base/variables.tf` の既定値をその ID に変えて PR を出す。
DB を作った後は確かめない（後からプランが売り止めになっても、動いている DB の更新は止めない）。

### Environment（作らなくてよい）

ワークフローが使う Environment（`poifo-apply`・`poifo-deploy`）は、最初にそのジョブを実行したときに GitHub が自動で作る。
AWS 側（bootstrap）は、この名前の Environment から来たトークンだけを apply / deploy ロールに入れる。

自動で作られた Environment には承認者もブランチ制限も付かないので、次のようにしてある。
- AWS を変えるジョブ（apply / destroy）は、main で手動実行したときだけ動く。main へのマージで自動 apply はしない
- デプロイは main へのマージで自動で動く（main 以外のブランチからは動かない）
- ワークフローのファイル自体を書き換えたブランチなら、ほかのブランチからでもロールに入れてしまう。ブランチを push できる（Write 権限がある）人だけが対象なので、Write 権限は信頼できる人だけに渡す

リポジトリの管理者がいれば、後から Settings → Environments → `poifo-apply` に Required reviewers（承認者）と Deployment branches（`main` のみ）を付けると、より安全になる（ワークフローの変更は不要）。

## 4. actions.lock を作る

使うアクションのコミットを固定する（タグは後から付け替えられるため）。

```powershell
gh extension install github/gh-actions-lock   # 初回だけ
gh actions-lock                               # .github/workflows/actions.lock を生成 → コミット
```

- `uses:` を追加・削除したら `gh actions-lock`、バージョンを上げたら `gh actions-lock --relock`
- 生成ファイルは手で編集しない
- （任意・管理者の設定）リポジトリ設定の **Require lockfile** を有効にすると、lock に無いアクションは動かない。管理者がいなければ設定しなくてよい（lock のコミットはそれでも有効）

## 5. 段階1: ドメインなしで構築

1. Actions → **接続確認（OIDC whoami）** → Run workflow。`sub` と `assumed-role/poifo-gha-plan/...` が出れば OK
2. **構築・削除（Terraform）** → action `plan`、stack `all` → サマリーで差分を確認
3. action `apply`、stack `all`

できるもの:
- base: マネージドDB `poifo-db`（MySQL 8.4、標準 1GB、外部非公開、自動バックアップ毎日 3:00 JST・7日分）、
  バックアップ用バケット `poifo-backup-<アカウントID>`、IAM ユーザー `poifo-backup-writer`
- app: Lightsail `poifo-api-a`（Ubuntu 24.04、1GB、自動スナップショット毎日 3:00 JST）、固定IP、ファイアウォール（443・80・22）、
  フロント用バケットと CloudFront（`https://xxxx.cloudfront.net`）

確認: ジョブサマリーの「接続先」にトップ画面の URL（`front_url`、ドメインなしなら `https://xxxx.cloudfront.net`）が出る。outputs には `db_endpoint`（Laravel の `DB_HOST`）も出る。
作り直す（destroy → apply）と CloudFront のアドレスが変わるので、そのたびにここで確かめ、Variables の `PUBLIC_SITE_URL` も直す。手元PCからは `terraform output -raw front_url` でも見られる。
DB は同じリージョンの Lightsail インスタンスからだけ接続できる（PC から直接はつながらない）。固定IP はサマリーに出さないので Lightsail コンソールか、
手元PCで `terraform output -raw static_ip`（下の「手元PCから state を見る」）で確認する。

この段階でサーバの初期設定（nginx・PHP・Laravel）とアプリ開発を進められる。

📝 学習メモ: DB をマネージドデータベースに分けたので、サーバを作り直しても DB は残る。
DB のバックアップ・OS 更新は Lightsail が行う。S3 への mysqldump は「アカウントの外へ持ち出せる形の控え」として続ける。

## 6. 段階2: 独自ドメインを付ける

1. Variables に `DOMAIN_NAME` を登録 → **構築・削除** → `apply` / `base`。outputs の `name_servers`（4つ）を控える
2. ドメインの管理元（クライアント側）で、ネームサーバをこの4つに変更する（サブドメインだけ使う場合はそのサブドメインの NS レコードを委任）。
   反映確認: `Resolve-DnsName example.jp -Type NS`
3. Secrets に `ORIGIN_VERIFY_SECRET`、必要なら `ADMIN_ALLOWED_CIDRS` を登録（ASP の送信元 IP はアプリの `.env` の受け口ごとの許可リスト（`POIFO_ADTRACK_ALLOWED_IPS` など）に入れる。backend/README.md）
4. Variables の `ENABLE_CUSTOM_DOMAIN` を `true` → **構築・削除** → `apply` / `app`
   - 証明書（`example.jp`・`api.`・`admin.`）、API 用と管理画面用の CloudFront、WAF 3つ、DNS レコード（`origin.` は固定IP）、通知メール用の SES（下の「通知メール」）ができる
   - 証明書の DNS 検証で数分かかる。ネームサーバが委任されていないと、ここで待ち続けて失敗する
5. サーバで `origin.example.jp` の Let's Encrypt 証明書を取る（[../server/README.md](../server/README.md) の5。`ORIGIN_HOST` と `ISSUE_CERT=true` を入れて初期設定スクリプトを再実行）
6. **CloudFront の定額プラン（Free）に加入する**（Terraform では扱えないのでコンソールで）
   - CloudFront コンソールで、フロント用（`poifo front`）・API 用（`poifo api`）・管理画面用（`poifo admin`）の3つそれぞれに Free プランを選ぶ。Web ACL は Terraform が作った `poifo-front` / `poifo-api` / `poifo-admin` を使う
   - Free プランはアカウントにつき3つまで（この3つでちょうど）、ルールは5個まで、ログ出力やカスタムのキャッシュ・オリジンリクエストポリシーは使えない。
     WAF でもヘッダー（Host など）を条件にするルールや SQLi・PHP・WordPress のマネージドルールは Pro 以上で、URI パスで絞り込むルールも拒否された例があるので使っていない（この構成はその範囲に収めてある）
   - Free が灰色で選べないときは、プラン画面に出る「含まれない機能」を見て相談する
   - 加入後に **更新（Terraform）** を手動実行し、plan が「No changes」になることを確認する。差分が出たら（特に `web_acl_id`）、apply せずに相談する
   - AWS の無料プラン（Free Tier プラン）のアカウントでは定額プランに加入できない

📝 学習メモ: Lightsail には AWS WAF を直接付けられないので、CloudFront を入口にして WAF を付け、
CloudFront を通らない直接アクセスは nginx が秘密ヘッダーの有無で拒否する。
CloudFront からオリジンへの Host は `origin.example.jp` になるため、どちらの入口か（`api.` / `admin.`）は
CloudFront Function が `x-poifo-viewer-host` ヘッダーに入れて渡す。値は CloudFront ごとに Terraform が埋め込んだ固定値で、閲覧者の Host ヘッダーは使わない
（API 用の CloudFront から管理画面のルートに入って、管理画面用 WAF の IP 制限を避けることはできない）。
閲覧者の IP も同じ Function が `x-poifo-viewer-ip`（ポートなし）に入れて渡す（ポストバックの送信元確認・回数制限用。LB を挟んでも変わらない）。
どちらも閲覧者が同名のヘッダーを送ってきても上書きされ、秘密ヘッダーのない直接アクセスは nginx が拒否するので、偽装できない。

WAF のルール（定額プラン Free の範囲。マネージドルールは `WAF_COUNT_MODE=true` の間は検知のみ）:

| Web ACL | ルール |
|---|---|
| `poifo-api`（api.） | AWS マネージドのコアルール / 同一 IP から5分に1,000回まで（`waf_rate_limit`） |
| `poifo-admin`（admin.） | 同一 IP から5分に500回まで（`waf_admin_rate_limit`） / コアルール / `ADMIN_ALLOWED_CIDRS` の IPv4・IPv6 を許可（IP セットだけで判定）。IP 制限ありのときは既定の動作がブロックになり、許可 IP 以外は止まる。未設定なら許可ルールを作らず全体を通す |
| `poifo-front`（フロント） | コアルール / 同一 IP から5分に1,000回まで |

ログイン関連の回数制限は WAF ではなくアプリで行う（Free では URI パスで絞り込むルールが使えないため）。
成果通知（`/postback/`）の送信元 IP は、下の「成果通知の受け口の IP 制限」で CloudFront とアプリの二重に確かめる。

### 成果通知の受け口の IP 制限（CloudFront Function）

API 用 CloudFront の Function（`terraform/app/functions/viewer-headers.js`）が、`/postback/<秘密の文字列>/<受け口>/...` へのアクセスを
受け口ごとの許可 IP と比べ、許可 IP 以外・一覧にない受け口は **404 を返してアプリまで届かせない**。
WAF（Free）ではパスごとの IP 制限ができないための代わりで、Function は Free でも使える。
アプリ側の確認（`VerifyPostbackSource`、`.env` の `POIFO_ADTRACK_ALLOWED_IPS` など）も残すので二重になる。

- 設定: Secrets に `POSTBACK_SOURCE_CIDRS` を JSON で登録 → **更新（Terraform）** を main で手動実行 → plan を確認して apply
  ```json
  {"adtrack": ["<セレスの送信元IP>/32"], "afb": ["<afb の送信元IP>/32"]}
  ```
  キーは URL の受け口の名前（`adtrack`、`gf-rewards` など、`/postback/<秘密の文字列>/` の次）。値は IP か CIDR（IPv6 も可）。
  一覧にない受け口（提携終了の `gf-rewards` など）と、値が `[]` の受け口は全て 404
- 未登録なら CloudFront では止めず、今までどおりアプリの確認だけになる
- 許可 IP を変えるときは、Secret と サーバの `.env`（`POIFO_ADTRACK_ALLOWED_IPS` など）の**両方**を直す。片方だけだと、そちらで止まる
- **CloudFront で止めた分は、アプリの受信ログ（管理画面）にも管理者への通知にも残らない**。
  ASP から「届いていない」と言われたら、まず Secret の IP が ASP の送信元と合っているかを確かめる（CloudFront の標準ログは Free では使えない）
- 秘密の文字列（パス）は Function では見ない（アプリが確かめる）ので、Secret には入れない

### 管理画面の IP 制限

`ADMIN_ALLOWED_CIDRS` に、管理画面に入る人の回線の範囲を書く。IPv4 と IPv6 で別々の IP セット（`poifo-admin-allowed-v4` / `-v6`）が作られる。

- 自宅などの IPv6 回線（IPoE。v6プラス・transix など）は、IPv6 のプレフィックス（`/64` など）で登録する。範囲はその回線の契約専用なので、他人と重ならない
- そうした回線の IPv4 は、ほかの利用者と共有されている（MAP-E・DS-Lite）。他人も通れてしまうので、IPv4 は登録しない
- IPv6 だけを登録すると、IPv4 でしかつながらない端末や回線からは入れなくなる

範囲の調べ方（外から見える IPv6 アドレスを出し、前半4つの区切りに `::/64` を付ける）:

Windows（PowerShell）:

```powershell
curl.exe -6 https://ifconfig.co
```

Mac（ターミナル）:

```bash
curl -6 https://ifconfig.co
```

例: `2001:db8:1:2:aaaa:bbbb:cccc:dddd` と出たら `2001:db8:1:2::/64`。複数の人・場所は並べて書く（`["2001:db8:1:2::/64","2001:db8:9:8::/64"]`）。

登録・変更したら **更新（Terraform）** を main で手動実行する。回線の範囲が変わって入れなくなったときも、Secret を直して同じように実行すれば戻せる（GitHub 側の作業なので、管理画面に入れなくても直せる）。

### メンテナンス中にする（MAINTENANCE_MODE）

サイトを止める作業（DB のプラン変更・メジャー更新など）のあいだ、CloudFront Function でサイトをメンテナンス表示にする（機能仕様 9.5）。
サイトのページは `/maintenance/` へリダイレクト、API は 503。成果通知（`/postback/`）・`/v1/maintenance`・管理画面（`admin.`）は通す。

| Variables | 既定 | 内容 |
|---|---|---|
| `MAINTENANCE_MODE` | `false` | `true` でメンテナンス中にする |

- 開始: Variables の `MAINTENANCE_MODE` を `true` にする → **更新（Terraform）** を main で手動実行 → plan を確認して apply。数分で効く
- 終了: `MAINTENANCE_MODE` を `false` にして、同じく apply
- 前もって管理画面の「メンテナンス予定」に予定を登録しておく（サイトの上部に予定が出て、直前から案件を止める。メンテ画面に終了予定が出る）
- 手順は [../server/README.md](../server/README.md) の「メンテナンス」

### 公開前のベーシック認証

作っている途中のサイトを人に見せないよう、フロントの CloudFront Function（`terraform/app/functions/front-index.js`）でベーシック認証をかけられる。
定額プラン（Free）の範囲（CloudFront Function は Free でも使える）で、WAF のルールは増えない。

- かける: Secrets に `FRONT_BASIC_AUTH`（`ID:パスワード`）を登録 → **更新（Terraform）** を main で手動実行 → plan を確認して apply。1〜数分で効く
- 外す（公開時）: Secrets の `FRONT_BASIC_AUTH` を削除 → 同じく **更新（Terraform）** で apply
- ID・パスワードを変える: Secret を上書きして apply
- 値は Terraform の中で sensitive 扱いなので、Actions のログには出ない。CloudFront Function のコードには Base64 で埋め込まれる（AWS コンソールで Function を開ける人には見える）
- 外したあとも、ブラウザが覚えた認証は送られ続けるが、無視されるだけで害はない

かけたあとの確認（PowerShell。`curl.exe` は Windows に入っている）:

```powershell
curl.exe -s -o NUL -w "%{http_code}`n" https://example.jp/                       # 401（認証なし）
curl.exe -s -o NUL -w "%{http_code}`n" -u "<ID>:<パスワード>" https://example.jp/  # 200
curl.exe -s -o NUL -w "%{http_code}`n" https://api.example.jp/up                 # 200（API には認証がかからない）
```

外部サービスへの影響:
- GF Rewards の成果通知（`api.` の `/postback/`）、案件の取り込み（サーバから GF Rewards へ）、LINE ログインの戻り先（`api.` の `/auth/line/callback`）、`/go/` はすべて `api.` なので影響しない
- LINE ログインのあと、ブラウザはフロント（`/auth/complete/`）に戻る。そこで ID・パスワードを聞かれることがあるが、入れればそのまま続く
- 提携先がサイトの審査でフロントを見るときは、ID・パスワードを伝えるか、その間だけ外す

### オリジン（サーバ）側の設定

nginx（秘密ヘッダーの確認、`/up` の例外、80番と443番）、PHP、deploy agent などは初期設定スクリプトでまとめて入れる（[../server/README.md](../server/README.md)）。
管理画面は IP 制限（WAF）と二要素認証をかける。

### イベント画像の置き場所（フロントのバケットの media/）

管理画面でアップロードしたイベントの画像は、フロントの S3 バケットの `media/events/` に置き、フロントと同じ CloudFront から `https://<domain>/media/events/...` で配信する（2026-11-29 yamada さん）。サーバのディスクには置かない。

- app スタックに、書けるのは `media/` の下だけの IAM ユーザー `poifo-media-uploader` がある（`terraform output media_uploader_user`）
- フロントのデプロイ（`deploy-frontend.yml`）は `media/*` を同期の対象から外しているので、デプロイしても画像は消えない
- 公開前のベーシック認証（CloudFront Function）は画像にもかかる

Terraform の外でやること: IAM コンソール → ユーザー → `poifo-media-uploader` → セキュリティ認証情報 → アクセスキーを作成し、サーバの `.env` の `MEDIA_AWS_ACCESS_KEY_ID` / `MEDIA_AWS_SECRET_ACCESS_KEY` に入れる。あわせて `MEDIA_BUCKET`（`terraform output front_bucket`）と `MEDIA_PUBLIC_URL`（`https://<domain>`）も入れる。

### 通知メール（Amazon SES）

アプリが管理者に送る通知メール（成果通知の異常など）は SES（東京リージョン）から送る。段階2の apply で次ができる。

- ドメイン `example.jp` の SES ID と、DKIM の CNAME 3つ（Route 53）。数分〜1時間ほどで SES コンソールの ID が「検証済み」になる
- 送信だけできる IAM ユーザー `poifo-ses-sender`（送信元は `@example.jp` のアドレスだけ）

Terraform の外でやること:

1. **bootstrap を手元PCで再 apply**（apply ロールに SES の権限を足したため。段階2の apply より前に）
2. SES コンソール（東京）→ ID → ID の作成 → E メールアドレス で、宛先（yamada さん・クライアント）を登録し、届いたメールのリンクを押してもらう。
   当面はサンドボックスのままなので、**確認済みのアドレスにしか送れない**（1日200通まで）。宛先のアドレスは個人情報なので Terraform（公開される Actions ログ）では扱わない
3. 送信は **SMTP の 587 番**（`email-smtp.ap-northeast-1.amazonaws.com`、STARTTLS）。Lightsail は 25 番ポートが塞がっているので 25 番は使わない。
   SMTP のパスワードは IAM のシークレットキーそのものではなく、そこから計算した値なので、次の手順で作る
   1. IAM コンソール → ユーザー → `poifo-ses-sender` → セキュリティ認証情報 → アクセスキーを作成（「AWS の外部で実行されるアプリケーション」）
   2. サーバで、リポジトリの `deploy/backend/server/ses-smtp-password.py` を実行し、シークレットキーを貼り付ける（履歴に残らないよう標準入力から読む）
      ```sh
      python3 ses-smtp-password.py
      ```
   3. サーバの `/var/www/poifo/shared/.env` に入れる（ほかの項目は backend/README.md の「本番の設定」）
      ```dotenv
      MAIL_MAILER=smtp
      MAIL_HOST=email-smtp.ap-northeast-1.amazonaws.com
      MAIL_PORT=587
      MAIL_USERNAME=<アクセスキー ID>
      MAIL_PASSWORD=<上で出力された値>
      MAIL_FROM_ADDRESS=no-reply@example.jp
      ```
   4. シークレットキーはどこにも残さない（必要になったらアクセスキーを作り直す）
   - SMTP の認証に失敗する場合は、SES コンソール → SMTP 設定 →「SMTP 認証情報の作成」で作った値を使ってもよい。
     ただしその場合は SES が別の IAM ユーザー（`ses-smtp-user.…`、送信元の制限なし）を作るので、`poifo-ses-sender` のアクセスキーは消す

費用: 1,000通あたり $0.10。通知だけなら月数円以下。

## 7. 日々の更新

1. ブランチで `terraform/` を変更して PR を作る → **更新（Terraform）** が plan を実行し、ジョブサマリーに差分が出る
2. 差分を確認して main にマージ → main でもう一度 plan（自動では apply しない）
3. **更新（Terraform）** を手動実行（Run workflow、main）→ plan → 変更があれば apply。Variables / Secrets だけを変えたとき（例: `ADMIN_ALLOWED_CIDRS` の変更、`WAF_COUNT_MODE` を `false` に）も同じ

1台目のサーバ・固定IP・DB・ホストゾーン・バックアップ用バケットを消す（作り直す）変更は止まる（台数を減らして2台目以降が消えるのは止めない）。
例えば `lightsail_bundle_id`（プラン）や `lightsail_blueprint_id`（OS）、`db_bundle_id` を変えると作り直しになるので止まる。

### サーバのプランを上げる・ミドルウェアを更新する（入れ替え）

1台目のサーバは、動いているものを直接触らず、新しいサーバを作って固定 IP を移す（入れ替え）。手順は [../server/README.md](../server/README.md) の「サーバの入れ替え」。

| Variables | 既定 | 内容 |
|---|---|---|
| `API_ACTIVE_SLOT` | `a` | 固定 IP を付けて使う枠（`a` = `poifo-api-a`、`b` = `poifo-api-b`）。入れ替えのときに切り替える |
| `API_STANDBY` | `false` | `true` で、使っていない方の枠に新しいサーバを作る。入れ替えが済んだら `false` に戻すと古い方が消える |
| `API_A_BUNDLE` / `API_B_BUNDLE` | （空） | 枠ごとのプラン（例 `small_3_0` = 2GB）。空なら既定の `micro_3_0`。サイズを変えるときは新しい方の枠に入れる |
| `API_A_BLUEPRINT` / `API_B_BLUEPRINT` | （空） | 枠ごとの OS イメージ。空なら既定の `ubuntu_24_04` |

更新ワークフローは、固定 IP が付いているサーバを消す・作り直す変更と、まだ無いサーバに固定 IP を移す変更を止める。
入れ替えは「作る → 移す → 消す」を別々の更新で行うことになり、移した後に問題があれば `API_ACTIVE_SLOT` を戻すだけで元に戻る。

DB のプランを上げるときは作り直しになる（DB のスナップショットから新しいプランで作る）。
MySQL のマイナー更新は Lightsail のメンテナンス時間（月曜 4:00 JST）に自動で入る。

### API サーバを増やす（ロードバランサー）

負荷が増えたら、手動で台数を増やし、API サーバの直前に Lightsail ロードバランサー（LB）を置く。
アプリは状態（セッション・キャッシュ・キュー・ロック）を DB に持つので、どの台に振り分けられても同じように動く。

```text
CloudFront（WAF）→ https://origin.<domain> ─┬ LB なし: 1台目の固定 IP
                                            └ LB あり: LB（HTTPS を終端）→ http://各サーバ:80
```

CloudFront のオリジンは最初から `origin.<domain>` なので、LB を入れる・外すときは DNS の向き先が変わるだけ。

| Variables | 既定 | 内容 |
|---|---|---|
| `API_SERVER_COUNT` | `1` | API サーバの台数（1〜5）。2台目以降は `poifo-api-2`、`poifo-api-3`…。デプロイもこの台数分の結果を待つ |
| `ENABLE_LOAD_BALANCER` | `false` | `true` で LB（$18/月、約2,700円）を作る。独自ドメインが必要。2台以上なら必須 |

費用は1台増やすごとに $7/月（約1,050円）、LB が $18/月。

手順（API を止めない順番）:
1. **1台目の nginx が LB 用になっているか確かめる**: LB からは HTTP（80番）で届き、ヘルスチェック（`/up`）は秘密ヘッダーなしで来る。
   初期設定スクリプト（[../server/README.md](../server/README.md)）の nginx は最初からそうなっているので、最新のスクリプトで設定していれば作業はない
   （古い設定のままなら `git pull` してスクリプトを再実行）。80番が HTTPS へのリダイレクトのままだと、LB に切り替わった時点でヘルスチェックが失敗し（301）、API が止まる
2. Variables の `ENABLE_LOAD_BALANCER` を `true` にし、**`API_SERVER_COUNT` は `1` のまま** **更新（Terraform）** を手動実行。
   `origin.<domain>` が LB に切り替わる。LB の証明書（`origin.<domain>`）の検証に数分かかり、`certificate_attachment` が失敗したら少し待って再実行する。
   Lightsail コンソールで LB のターゲットが「正常」になり、API が LB 経由で動くことを確認する
3. `API_SERVER_COUNT` を `2` にして、もう一度 **更新（Terraform）** を手動実行。2台目が作られ、LB にもつながる（準備が済むまではヘルスチェックで外される）
4. 2台目を1台目と同じように準備する（[../server/README.md](../server/README.md) の初期設定スクリプト。LB があるので `ISSUE_CERT=false`、DB ユーザーの作成は不要）。
   **`.env` は全台同じ内容にする**（`APP_KEY` は口座番号の暗号化に使うので、違うと復号できない）。
   deploy agent の設定は `SERVER_NAME=api-2`、**`MIGRATE=false`**（`MIGRATE=true` は必ず1台だけ。2台とも true にすると、migrate の完了前にほかの台が切り替わることがある）
5. 「デプロイ（バックエンド）」を手動実行し、全台が同じリリースになることを確認する

手順3から4の間（2台目の準備が済むまで）は、デプロイのワークフローが `API_SERVER_COUNT` 台分の結果を待って失敗する。準備が済んでから手順5で出し直せばよい。

減らすときは `API_SERVER_COUNT` を下げて更新を実行する（番号の大きいサーバから消える）。1台に戻したら `ENABLE_LOAD_BALANCER` も `false` にできる。

## 8. 削除

1. 定額プランに加入しているディストリビューションは、先にコンソールで解約する（Free は即時解約）
2. **構築・削除** → action `destroy`、stack `app`、confirm に `app` と入力
   - 削除前に、固定 IP の付いたサーバの手動スナップショット（`poifo-api-a-before-destroy-日時` など）を自動で取る。自動スナップショットはインスタンスと一緒に消えるため
   - 手動スナップショットは自分で消すまで残り、$0.05/GB・月かかる
3. base も消すときは、バックアップ用バケットを空にし、`poifo-backup-writer` のアクセスキーを削除してから、`destroy` / `base`（confirm に `base`）。
   DB は最終スナップショット（`poifo-db-final-<DB作成日時>`）を残してから消える。名前の日時は削除日ではなく DB を作った日時。
   ホストゾーンを消すとネームサーバが変わるので、再構築時はドメイン側の設定もやり直しになる

## うまくいかない時

| エラー | 原因と対処 |
|---|---|
| `Not authorized to perform sts:AssumeRoleWithWebIdentity` | sub の不一致。whoami の `sub` と bootstrap の `github_repo` / `github_owner_id` / `github_repo_id` / `apply_environment` を比べる。main 以外から実行していないか |
| `Could not load credentials from any providers` | Secrets 名の打ち間違い、または fork からの PR |
| `InvalidBucketName`（先頭に BOM） | PowerShell のパイプで Secret を登録した。`--body` で登録し直す |
| `AccessDenied ... <action>` | apply ロールの権限不足。bootstrap の `apply_regional_actions` などに足して手元PCで再 apply |
| ⛔ 削除・作り直しを含むため止めました | 上の「誤削除の防止」。変数の変更でサーバが作り直しにならないか確認する |
| ACM 証明書の検証が終わらない | ネームサーバの委任が済んでいない（手順6の2） |
| `DB_MASTER_PASSWORD ... を登録してください` | base の apply には DB のマスターパスワードが必要 |
| `ORIGIN_VERIFY_SECRET ... を登録してください` | 独自ドメイン有効時は32文字以上の秘密ヘッダーが必要 |
| `Error acquiring the state lock` | 別の実行中、または中断でロックが残った。他に動いていないのを確かめて手元PCで `terraform force-unlock <ID>` |
| ディストリビューションを削除できない | 定額プランに加入中。コンソールで解約してから destroy |
| lockfile 関連のエラー | `uses:` を変えたのに actions.lock を更新していない → `gh actions-lock` |

### 手元PCから state を見る（output 確認・緊急時）

```powershell
cd terraform/app   # または terraform/base
terraform init -reconfigure `
  -backend-config="bucket=poifo-tfstate-<アカウントID>" `
  -backend-config="key=app/terraform.tfstate" `
  -backend-config="region=ap-northeast-1" `
  -backend-config="use_lockfile=true"
terraform output
terraform output -raw static_ip
```

## まだやっていないこと

- アプリのデプロイは [../deploy/README.md](../deploy/README.md)（app スタックにリリース置き場 `poifo-deploy-<アカウントID>` とサーバ用 IAM ユーザー `poifo-deploy-agent` がある）
- サーバの初期設定（nginx・PHP・バックアップ・監視）と DB のアプリ用ユーザー作成は Terraform の対象外。[../server/README.md](../server/README.md) のスクリプトと手順で行う
- 1台構成でのサーバの入れ替え（新しいサーバを作って切り替える）の Terraform での手順化は未着手
