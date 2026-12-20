# サーバのログを CloudWatch Logs にためる（サーバ側は Fluent Bit、設定は deploy/backend/server/fluent-bit/）。
# ロググループごとに、台ごとのログストリーム（deploy-agent.env の SERVER_NAME）に書く。
# サーバのローカルのログもこれまで通り残る（logrotate・Laravel の daily の保存日数のまま）

locals {
  # キー = ロググループ名の末尾、値 = 中身（説明のため）
  server_log_groups = {
    app          = "Laravel（storage/logs/laravel-日付.log）"
    nginx-access = "nginx のアクセスログ"
    nginx-error  = "nginx のエラーログ"
    php-fpm      = "PHP-FPM（/var/log/php8.5-fpm.log）"
    queue        = "キューのワーカー（poifo-queue / poifo-queue-gift、journald）"
    deploy       = "deploy agent（poifo-deploy-agent、journald）"
    db-backup    = "DB のバックアップ（/var/log/poifo-db-backup.log）"
  }
}

resource "aws_cloudwatch_log_group" "server" {
  for_each          = local.server_log_groups
  name              = "/${var.project}/${each.key}"
  retention_in_days = var.log_retention_days
}

# サーバの Fluent Bit 用。上のロググループにログを書くことだけできる（読む・消すはできない）。
# アクセスキーは Terraform では作らない（state に残るため）。コンソールで発行してサーバの /etc/poifo/log-agent.env に置く
resource "aws_iam_user" "log_agent" {
  name = "${var.project}-log-agent"
}

data "aws_iam_policy_document" "log_agent" {
  statement {
    sid       = "WriteServerLogs"
    actions   = ["logs:CreateLogStream", "logs:PutLogEvents", "logs:DescribeLogStreams"]
    resources = flatten([for g in aws_cloudwatch_log_group.server : [g.arn, "${g.arn}:log-stream:*"]])
  }
}

resource "aws_iam_user_policy" "log_agent" {
  name   = "log-agent"
  user   = aws_iam_user.log_agent.name
  policy = data.aws_iam_policy_document.log_agent.json
}
