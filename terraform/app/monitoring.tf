# 外部監視（2026-12-20 yamada さん）。アプリが5分ごとに CloudWatch に合図（カスタムメトリクス）を送り、
# 合図が15分途絶えたら SNS で管理者にメールする（送る側は backend/app/Services/Monitoring/Heartbeat.php）。
# 管理者メール（アプリの POIFO_ALERT_EMAILS）はキュー経由なので、DB やワーカーが止まると届かない。こちらは AWS 側から送る。
# 費用は CloudWatch・SNS の毎月の無料枠（アラーム10個・カスタムメトリクス10個・メール1,000通）の中。

locals {
  monitor_namespace = var.project

  # 合図ごとのアラーム（キー = アラーム名の末尾）。途絶えた（データなし）ときも「異常」として扱う
  heartbeat_alarms = merge(
    {
      heartbeat = {
        description = "サーバ・DB・定期処理（cron）のどれかが止まっています（合図が15分届いていません）"
        metric      = "Heartbeat"
        dimensions  = {}
      }
      queue-default = {
        description = "キューのワーカー poifo-queue が止まっています（メール送信などが止まります）"
        metric      = "QueueHeartbeat"
        dimensions  = { Queue = "default" }
      }
    },
    var.monitor_gift_queue ? {
      queue-gift = {
        description = "デジタルギフト発行のワーカー poifo-queue-gift が止まっています（ギフトの発行が止まります）"
        metric      = "QueueHeartbeat"
        dimensions  = { Queue = "digital-gift" }
      }
    } : {}
  )
}

resource "aws_sns_topic" "alarms" {
  name = "${var.project}-alarms"
}

# メールの宛先（購読）は Terraform で扱わない（アドレスは個人情報で、Actions のログは公開されるため。SES の宛先と同じ扱い）。
# SNS のコンソールでこのトピックにメールの購読を足し、届いた確認メールのリンクを押す（docs/infra/README.md「外部監視」）

resource "aws_cloudwatch_metric_alarm" "heartbeat" {
  for_each = local.heartbeat_alarms

  alarm_name        = "${var.project}-${each.key}"
  alarm_description = each.value.description
  namespace         = local.monitor_namespace
  metric_name       = each.value.metric
  dimensions        = each.value.dimensions
  statistic         = "Sum"
  period            = 300
  # 5分 × 3回続けて合図がない（＝15分途絶えた）ら知らせる。デプロイ中の短い停止では鳴らない
  evaluation_periods  = 3
  datapoints_to_alarm = 3
  comparison_operator = "LessThanThreshold"
  threshold           = 1
  treat_missing_data  = "breaching"

  alarm_actions = [aws_sns_topic.alarms.arn]
  ok_actions    = [aws_sns_topic.alarms.arn]
}

resource "aws_cloudwatch_metric_alarm" "disk_free" {
  alarm_name          = "${var.project}-disk-free"
  alarm_description   = "サーバのディスクの空きが15%を切りました（ログなどを確認してください）"
  namespace           = local.monitor_namespace
  metric_name         = "DiskFreePercent"
  statistic           = "Minimum"
  period              = 300
  evaluation_periods  = 3
  datapoints_to_alarm = 3
  comparison_operator = "LessThanThreshold"
  threshold           = 15
  # 合図そのものが途絶えたときは heartbeat のアラームが知らせるので、こちらは鳴らさない
  treat_missing_data = "notBreaching"

  alarm_actions = [aws_sns_topic.alarms.arn]
  ok_actions    = [aws_sns_topic.alarms.arn]
}

# アプリが合図を送る権限。イベント画像用の IAM ユーザー（アプリの .env に MEDIA_AWS_* のキーがある）に足す。
# 送れるのはこのプロジェクトの名前空間の数値だけ（PutMetricData はリソースで絞れないので名前空間の条件で絞る）
data "aws_iam_policy_document" "media_uploader_metrics" {
  statement {
    sid       = "PutHeartbeatMetrics"
    actions   = ["cloudwatch:PutMetricData"]
    resources = ["*"]
    condition {
      test     = "StringEquals"
      variable = "cloudwatch:namespace"
      values   = [local.monitor_namespace]
    }
  }
}

resource "aws_iam_user_policy" "media_uploader_metrics" {
  name   = "put-heartbeat-metrics"
  user   = aws_iam_user.media_uploader.name
  policy = data.aws_iam_policy_document.media_uploader_metrics.json
}
