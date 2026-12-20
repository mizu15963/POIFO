#!/usr/bin/env bash
# POIFO の API サーバ（Lightsail、Ubuntu 24.04）の初期設定。root で実行する。
# 何度実行してもよい（入っているものは飛ばし、設定ファイルは置き直す）。設定を変えたら直して再実行する。
# 1台目・増やした台・入れ替えで作った新しい台、どれも同じ手順で使う。
#
#   git clone https://github.com/mizu15963/POIFO.git /opt/poifo-src
#   sudo /opt/poifo-src/deploy/backend/server/setup-server.sh
#
# 初回は /etc/poifo/server.env・deploy-agent.env・/var/www/poifo/shared/.env の雛形を作って止まるので、
# 値を入れてからもう一度実行する（手順は docs/server/README.md）。
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
CONF_DIR=/etc/poifo
APP_DIR=/var/www/poifo
PHP_VER=8.5

log() { printf '\n==> %s\n' "$*"; }
die() { printf 'エラー: %s\n' "$*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "root で実行してください（sudo $0）"
. /etc/os-release
[[ "${ID}" == "ubuntu" && "${VERSION_ID}" == "24.04" ]] || die "Ubuntu 24.04 向けです（今は ${PRETTY_NAME}）"

# ---------------- 設定ファイル（なければ雛形を置いて止まる） ----------------
install -d -m 700 "$CONF_DIR"
missing=()
[[ -f $CONF_DIR/server.env ]] || { install -m 600 "$HERE/server.env.example" "$CONF_DIR/server.env"; missing+=("$CONF_DIR/server.env"); }
[[ -f $CONF_DIR/deploy-agent.env ]] || { install -m 600 "$HERE/deploy-agent.env.example" "$CONF_DIR/deploy-agent.env"; missing+=("$CONF_DIR/deploy-agent.env"); }

# shellcheck disable=SC1091
. "$CONF_DIR/server.env"
ORIGIN_HOST=${ORIGIN_HOST:-}
ISSUE_CERT=${ISSUE_CERT:-false}
CERTBOT_EMAIL=${CERTBOT_EMAIL:-}
SWAP_SIZE=${SWAP_SIZE:-2G}
DIGITAL_GIFT_WORKER=${DIGITAL_GIFT_WORKER:-false}
ORIGIN_VERIFY_SECRET=${ORIGIN_VERIFY_SECRET:-}
if [[ ${#missing[@]} -eq 0 ]]; then
  [[ -n "$ORIGIN_VERIFY_SECRET" ]] || missing+=("$CONF_DIR/server.env（ORIGIN_VERIFY_SECRET）")
  if [[ -n "$ORIGIN_VERIFY_SECRET" && ! "$ORIGIN_VERIFY_SECRET" =~ ^[A-Za-z0-9_-]{32,}$ ]]; then
    die "ORIGIN_VERIFY_SECRET は32文字以上の英数字（GitHub Secrets と同じ値）にしてください"
  fi
  grep -q '^DEPLOY_BUCKET=.\+' "$CONF_DIR/deploy-agent.env" || missing+=("$CONF_DIR/deploy-agent.env（アクセスキー・DEPLOY_BUCKET・SERVER_NAME・MIGRATE）")
fi

# ---------------- OS ----------------
log "タイムゾーン・スワップ・自動更新"
timedatectl set-timezone Asia/Tokyo
if ! swapon --show=NAME --noheadings | grep -qx /swapfile; then
  [[ -f /swapfile ]] || { fallocate -l "$SWAP_SIZE" /swapfile; chmod 600 /swapfile; mkswap /swapfile >/dev/null; }
  swapon /swapfile
fi
grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
echo 'vm.swappiness=10' > /etc/sysctl.d/99-poifo.conf && sysctl -q -p /etc/sysctl.d/99-poifo.conf

log "パッケージ"
export DEBIAN_FRONTEND=noninteractive
if ! grep -rqs "ondrej/php" /etc/apt/sources.list.d/; then
  apt-get update -q
  apt-get install -y -q software-properties-common
  add-apt-repository -y ppa:ondrej/php   # Ubuntu 24.04 の標準は PHP 8.3 のため
fi
apt-get update -q
php_pkgs=("php${PHP_VER}-fpm" "php${PHP_VER}-cli" "php${PHP_VER}-mbstring" "php${PHP_VER}-intl" "php${PHP_VER}-xml"
  "php${PHP_VER}-curl" "php${PHP_VER}-mysql" "php${PHP_VER}-bcmath" "php${PHP_VER}-zip")
# PHP 8.5 から OPcache は本体に組み込み。別パッケージがある版だけ入れる
if apt-cache policy "php${PHP_VER}-opcache" | grep -q 'Candidate: [0-9]'; then
  php_pkgs+=("php${PHP_VER}-opcache")
fi
apt-get install -y -q \
  nginx certbot python3-certbot-dns-route53 jq unzip curl mysql-client unattended-upgrades "${php_pkgs[@]}"
# 自動更新（unattended-upgrades）は既定で Ubuntu 公式だけが対象。PHP（ondrej/php の PPA）の修正も自動で入れる。
# PHP-FPM はパッケージの更新時に自動で再起動される
cat > /etc/apt/apt.conf.d/52poifo-unattended-upgrades <<'EOF'
// setup-server.sh が置く。ondrej/php の PPA も自動更新の対象にする
Unattended-Upgrade::Origins-Pattern {
        "origin=LP-PPA-ondrej-php";
};
EOF
dpkg-reconfigure -f noninteractive unattended-upgrades

if ! command -v aws >/dev/null; then
  log "AWS CLI"
  tmp=$(mktemp -d)
  curl -sSfL "https://awscli.amazonaws.com/awscli-exe-linux-$(uname -m).zip" -o "$tmp/awscliv2.zip"
  unzip -q "$tmp/awscliv2.zip" -d "$tmp" && "$tmp/aws/install"
  rm -rf "$tmp"
fi

# マネージドDB へ TLS で接続するための CA（.env の MYSQL_ATTR_SSL_CA に指定する）
curl -sSfL https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem -o "$CONF_DIR/rds-global-bundle.pem.new" \
  && mv "$CONF_DIR/rds-global-bundle.pem.new" "$CONF_DIR/rds-global-bundle.pem"
chmod 755 "$CONF_DIR" && chmod 644 "$CONF_DIR/rds-global-bundle.pem"
chmod 600 "$CONF_DIR"/*.env

# ---------------- アプリのディレクトリ ----------------
log "ディレクトリと .env"
install -d -m 755 "$APP_DIR" "$APP_DIR/releases" "$APP_DIR/shared" /var/www/letsencrypt
for d in app/public framework/cache/data framework/cache/locks framework/sessions framework/views logs; do
  install -d -o www-data -g www-data -m 775 "$APP_DIR/shared/storage/$d"
done
if [[ ! -f $APP_DIR/shared/.env ]]; then
  install -o root -g www-data -m 640 /dev/null "$APP_DIR/shared/.env"
  missing+=("$APP_DIR/shared/.env（項目は backend/README.md の「本番の設定」。2台目以降は1台目と同じ内容）")
fi
chown root:www-data "$APP_DIR/shared/.env" && chmod 640 "$APP_DIR/shared/.env"

if [[ ${#missing[@]} -gt 0 ]]; then
  printf '\n次のファイルに値を入れてから、もう一度実行してください:\n'
  printf '  - %s\n' "${missing[@]}"
  exit 2
fi

# ---------------- PHP ----------------
log "PHP ${PHP_VER}"
install -m 644 "$HERE/php-fpm-poifo.conf" "/etc/php/${PHP_VER}/fpm/pool.d/zz-poifo.conf"
install -m 644 "$HERE/php-poifo.ini" "/etc/php/${PHP_VER}/fpm/conf.d/99-poifo.ini"
install -m 644 "$HERE/php-poifo.ini" "/etc/php/${PHP_VER}/cli/conf.d/99-poifo.ini"
# コマンドの php（キューのワーカー・cron・deploy agent が使う）を PHP_VER に固定する。
# PPA の自動更新で新しい版の CLI が入ると、既定では一番新しい版を指してしまい、拡張の入っていない版で動くため
update-alternatives --set php "/usr/bin/php${PHP_VER}"
# deploy agent がデプロイ後に reload する FPM も PHP_VER にそろえる（雛形や古い台からのコピーで古い版が残っていると、
# nginx は新しい版につながるのに古い版を reload し続け、新しいコードが読み込まれないため）
if grep -q '^PHP_FPM_SERVICE=' "$CONF_DIR/deploy-agent.env" \
  && ! grep -qx "PHP_FPM_SERVICE=php${PHP_VER}-fpm" "$CONF_DIR/deploy-agent.env"; then
  sed -i "s/^PHP_FPM_SERVICE=.*/PHP_FPM_SERVICE=php${PHP_VER}-fpm/" "$CONF_DIR/deploy-agent.env"
  echo "deploy-agent.env の PHP_FPM_SERVICE を php${PHP_VER}-fpm に書き換えました"
fi
# 設定のキャッシュ（bootstrap/cache/config.php）を PHP_VER で作り直す。config/database.php の
# Pdo\Mysql::ATTR_SSL_CA などの定数は、キャッシュに「数値」で焼き込まれ、その数値は PHP の版で違う
# （8.4 は 1009、8.5 は 1008）。古い版で作ったキャッシュを新しい版で読むと別の SSL 設定として渡り、
# 「Cannot connect to MySQL using SSL」で DB に一切つながらなくなる（2026-12-20 の障害）
if [[ -e $APP_DIR/current ]]; then
  app_user=$(sed -n 's/^APP_USER=//p' "$CONF_DIR/deploy-agent.env" | tail -n 1)
  for c in config:cache route:cache event:cache; do
    sudo -u "${app_user:-www-data}" "/usr/bin/php${PHP_VER}" "$APP_DIR/current/artisan" "$c" --no-interaction
  done
fi
systemctl enable -q "php${PHP_VER}-fpm"
systemctl restart "php${PHP_VER}-fpm"

# ---------------- nginx と証明書 ----------------
render_nginx() { # $1: HTTPS を含めるか
  local https=""
  if [[ "$1" == "true" ]]; then
    https=$(sed "s|__ORIGIN_HOST__|${ORIGIN_HOST}|g" "$HERE/nginx/https-server.conf")
  fi
  # 秘密の値は英数字だけ（上で確認済み）なので、そのまま置き換えてよい
  sed -e "s|__ORIGIN_VERIFY_SECRET__|${ORIGIN_VERIFY_SECRET}|" "$HERE/nginx/poifo.conf.template" \
    | awk -v block="$https" '{ if ($0 == "__HTTPS_SERVER__") print block; else print }' \
    > /etc/nginx/sites-available/poifo.new
  chmod 640 /etc/nginx/sites-available/poifo.new && chown root:www-data /etc/nginx/sites-available/poifo.new
  mv /etc/nginx/sites-available/poifo.new /etc/nginx/sites-available/poifo
}

log "nginx"
install -m 644 "$HERE/nginx/poifo-app.conf" /etc/nginx/snippets/poifo-app.conf
rm -f /etc/nginx/sites-enabled/default
ln -sfn /etc/nginx/sites-available/poifo /etc/nginx/sites-enabled/poifo
cert_dir="/etc/letsencrypt/live/${ORIGIN_HOST}"
have_cert=false
[[ -n "$ORIGIN_HOST" && -f "$cert_dir/fullchain.pem" ]] && have_cert=true
render_nginx "$have_cert"
nginx -t -q
systemctl enable -q nginx
systemctl reload nginx || systemctl restart nginx

if [[ "$ISSUE_CERT" == "true" && -n "$ORIGIN_HOST" && "$have_cert" == "false" ]]; then
  log "Let's Encrypt（${ORIGIN_HOST}、DNS で確認）"
  # DNS-01 で確認するので、固定 IP がまだ別のサーバを指していても（入れ替え用の新しいサーバでも）取れる。
  # Route 53 への書き込みは deploy agent と同じ IAM ユーザー（_acme-challenge.origin.<domain> の TXT だけ書ける）。
  # 自動更新（certbot の timer）でも使うので、root の AWS 認証情報として置く
  install -d -m 700 /root/.aws
  (
    # shellcheck disable=SC1091
    . "$CONF_DIR/deploy-agent.env"
    umask 077
    printf '[default]\naws_access_key_id = %s\naws_secret_access_key = %s\n' "$AWS_ACCESS_KEY_ID" "$AWS_SECRET_ACCESS_KEY" > /root/.aws/credentials
  )
  email_args=(--register-unsafely-without-email)
  [[ -n "$CERTBOT_EMAIL" ]] && email_args=(--email "$CERTBOT_EMAIL")
  certbot certonly --dns-route53 -d "$ORIGIN_HOST" \
    --non-interactive --agree-tos "${email_args[@]}" \
    || die "証明書を取れませんでした。ドメインの段階2が済んでいるか（Route 53 のゾーン、deploy agent ユーザーの acme-dns 権限）を確認してください"
  render_nginx true
  nginx -t -q && systemctl reload nginx
fi
# 更新後に nginx を読み直す（certbot の timer が自動で更新する）
install -d /etc/letsencrypt/renewal-hooks/deploy
printf '#!/bin/sh\nsystemctl reload nginx\n' > /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
chmod 755 /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh

# ---------------- deploy agent・キュー・cron ----------------
log "deploy agent・キュー・cron"
install -m 755 "$HERE/poifo-deploy-agent.sh" /usr/local/bin/poifo-deploy-agent
install -m 755 "$HERE/poifo-db-backup.sh" /usr/local/bin/poifo-db-backup
install -m 644 "$HERE/poifo-deploy-agent.service" "$HERE/poifo-deploy-agent.timer" "$HERE/poifo-queue.service" "$HERE/poifo-queue-gift.service" /etc/systemd/system/
install -m 644 "$HERE/poifo.cron" /etc/cron.d/poifo
systemctl daemon-reload
systemctl enable -q --now poifo-deploy-agent.timer
if [[ -e $APP_DIR/current ]]; then
  # 動いているワーカーは古い版の PHP・古い設定のまま残るので、起動済みでも再起動する
  systemctl enable -q poifo-queue && systemctl restart poifo-queue
  # デジタルギフトの発行は、先方に登録した固定IPの台だけ（server.env の DIGITAL_GIFT_WORKER=true）
  if [[ "$DIGITAL_GIFT_WORKER" == "true" ]]; then
    systemctl enable -q poifo-queue-gift && systemctl restart poifo-queue-gift
    echo "デジタルギフトの発行のワーカー: この台で動かします"
  else
    systemctl disable -q --now poifo-queue-gift 2>/dev/null || true
    echo "デジタルギフトの発行のワーカー: この台では動かしません（DIGITAL_GIFT_WORKER=false）"
  fi
else
  echo "まだデプロイされていないので、キューのワーカーは最初のデプロイの後に起動します（もう一度このスクリプトを実行する）"
fi

# DB のバックアップ（backup.env がある台だけ。通常は MIGRATE=true の1台）
if [[ -f $CONF_DIR/backup.env ]]; then
  chmod 600 "$CONF_DIR/backup.env"
  echo "30 3 * * * root /usr/local/bin/poifo-db-backup >> /var/log/poifo-db-backup.log 2>&1" > /etc/cron.d/poifo-db-backup
  chmod 644 /etc/cron.d/poifo-db-backup
else
  rm -f /etc/cron.d/poifo-db-backup
fi

# ログを CloudWatch Logs に送る（log-agent.env がある台だけ。ロググループは terraform/app/logs.tf）
if [[ -f $CONF_DIR/log-agent.env ]]; then
  log "ログの送信（Fluent Bit → CloudWatch Logs）"
  chmod 600 "$CONF_DIR/log-agent.env"
  grep -q '^AWS_ACCESS_KEY_ID=.\+' "$CONF_DIR/log-agent.env" || die "$CONF_DIR/log-agent.env に poifo-log-agent のアクセスキーを入れてください"
  if [[ ! -f /etc/apt/sources.list.d/fluent-bit.list ]]; then
    curl -sSfL https://packages.fluentbit.io/fluentbit.key | gpg --dearmor --yes -o /usr/share/keyrings/fluentbit-keyring.gpg
    echo "deb [signed-by=/usr/share/keyrings/fluentbit-keyring.gpg] https://packages.fluentbit.io/ubuntu/${VERSION_CODENAME} ${VERSION_CODENAME} main" > /etc/apt/sources.list.d/fluent-bit.list
    apt-get update -q
  fi
  apt-get install -y -q fluent-bit
  install -d -m 700 /var/lib/fluent-bit
  install -m 644 "$HERE/fluent-bit/poifo.yaml" /etc/fluent-bit/poifo.yaml
  install -d /etc/systemd/system/fluent-bit.service.d
  install -m 644 "$HERE/fluent-bit/fluent-bit.service.d.conf" /etc/systemd/system/fluent-bit.service.d/poifo.conf
  # ログストリーム名 = 台の名前（deploy agent と同じ SERVER_NAME。空ならホスト名）
  server_name=$(sed -n 's/^SERVER_NAME=//p' "$CONF_DIR/deploy-agent.env" | tail -n 1)
  server_name=${server_name:-$(hostname)}
  printf '[Service]\nEnvironment=POIFO_SERVER_NAME=%s\n' "$server_name" > /etc/systemd/system/fluent-bit.service.d/server-name.conf
  systemctl daemon-reload
  systemctl enable -q fluent-bit
  systemctl restart fluent-bit
  sleep 3
  systemctl is-active -q fluent-bit || die "Fluent Bit が起動しませんでした（journalctl -u fluent-bit -n 50 で確認）"
  echo "ログの送信: CloudWatch Logs の /poifo/* に、ログストリーム ${server_name} で送ります"
else
  if systemctl list-unit-files fluent-bit.service >/dev/null 2>&1; then
    systemctl disable -q --now fluent-bit 2>/dev/null || true
  fi
  echo "ログの送信: しません（$CONF_DIR/log-agent.env がない）"
fi

log "完了"
if [[ -n "$ORIGIN_HOST" && -f "/etc/letsencrypt/live/${ORIGIN_HOST}/fullchain.pem" ]]; then echo "nginx: HTTP(80) / HTTPS(443, ${ORIGIN_HOST})"; else echo "nginx: HTTP(80)"; fi
echo "確認: curl -s -o /dev/null -w '%{http_code}\n' http://localhost/up   # デプロイ後は 200"
