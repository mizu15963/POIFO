# AWS WAF（CloudFront 用は us-east-1・CLOUDFRONT スコープ）。独自ドメイン有効時だけ作る。
# CloudFront 定額プラン（Free）に収める。Free の制約:
#   - ルールは5個まで（マネージドルールグループも1個と数える）
#   - ヘッダーで条件を書くルール（Host で admin. を見分けるなど）は Pro 以上
#   - SQLi・PHP・WordPress のマネージドルールは Pro 以上
#   - URI パスで絞り込むルール（/postback/ だけ IP 制限、/auth/ だけ回数制限など）も入れると
#     WAFFeatureNotIncludedInPricingPlanException で拒否される例がある（他プロジェクトの実例）ので使わない
# 定額プランに入るまでは従量課金（Web ACL $5/月＋ルール $1/月、時間割り）。
#
# API 用（2個）: コアルール / 全体のレート制限
#   ポストバックの送信元 IP の確認はアプリ（POIFO_POSTBACK_ALLOWED_IPS と x-poifo-viewer-ip）が行う。
#   ログインの回数制限もアプリ側
# 管理画面用（2〜4個）: レート制限 / コアルール / 許可する IP（IPv4・IPv6 それぞれ、ADMIN_ALLOWED_CIDRS にあるときだけ）
#   IP 制限ありのときは既定の動作を「ブロック」にし、許可 IP のルールに合ったものだけ通す
#   （論理文 OR を使わず、IP セットの参照だけで組む。Free の範囲で確実に動く形にするため）
# フロント用（2個）: コアルール / レート制限
locals {
  # sensitive のままだと count・for_each に使えないので、件数と振り分けだけを外に出す
  admin_cidrs_v4       = [for c in var.admin_allowed_cidrs : trimspace(c) if !strcontains(c, ":")]
  admin_cidrs_v6       = [for c in var.admin_allowed_cidrs : lower(trimspace(c)) if strcontains(c, ":")]
  waf_admin_v4_enabled = nonsensitive(length(local.admin_cidrs_v4) > 0)
  waf_admin_v6_enabled = nonsensitive(length(local.admin_cidrs_v6) > 0)
  waf_admin_ip_enabled = local.waf_admin_v4_enabled || local.waf_admin_v6_enabled
}

# WAF の IP セットは IPv4 と IPv6 で別々に作る必要がある
resource "aws_wafv2_ip_set" "admin_v4" {
  count              = local.custom_domain && local.waf_admin_v4_enabled ? 1 : 0
  provider           = aws.us_east_1
  name               = "${var.project}-admin-allowed-v4"
  scope              = "CLOUDFRONT"
  ip_address_version = "IPV4"
  addresses          = local.admin_cidrs_v4
}

resource "aws_wafv2_ip_set" "admin_v6" {
  count              = local.custom_domain && local.waf_admin_v6_enabled ? 1 : 0
  provider           = aws.us_east_1
  name               = "${var.project}-admin-allowed-v6"
  scope              = "CLOUDFRONT"
  ip_address_version = "IPV6"
  addresses          = local.admin_cidrs_v6
}

resource "aws_wafv2_web_acl" "api" {
  count    = local.custom_domain ? 1 : 0
  provider = aws.us_east_1
  name     = "${var.project}-api"
  scope    = "CLOUDFRONT"

  default_action {
    allow {}
  }

  # 1. AWS マネージドルール（コアルール）。waf_managed_rules_count_mode = true の間は検知のみ
  rule {
    name     = "AWSManagedRulesCommonRuleSet"
    priority = 10
    override_action {
      dynamic "count" {
        for_each = var.waf_managed_rules_count_mode ? [1] : []
        content {}
      }
      dynamic "none" {
        for_each = var.waf_managed_rules_count_mode ? [] : [1]
        content {}
      }
    }
    statement {
      managed_rule_group_statement {
        vendor_name = "AWS"
        name        = "AWSManagedRulesCommonRuleSet"
      }
    }
    visibility_config {
      cloudwatch_metrics_enabled = true
      metric_name                = "${var.project}-api-AWSManagedRulesCommonRuleSet"
      sampled_requests_enabled   = true
    }
  }

  # 2. 全体のレート制限
  rule {
    name     = "rate-limit"
    priority = 20
    action {
      block {}
    }
    statement {
      rate_based_statement {
        limit                 = var.waf_rate_limit
        aggregate_key_type    = "IP"
        evaluation_window_sec = 300
      }
    }
    visibility_config {
      cloudwatch_metrics_enabled = true
      metric_name                = "${var.project}-api-rate"
      sampled_requests_enabled   = true
    }
  }

  visibility_config {
    cloudwatch_metrics_enabled = true
    metric_name                = "${var.project}-api"
    sampled_requests_enabled   = true
  }
}

resource "aws_wafv2_web_acl" "admin" {
  count    = local.custom_domain ? 1 : 0
  provider = aws.us_east_1
  name     = "${var.project}-admin"
  scope    = "CLOUDFRONT"

  # IP 制限ありのときは、下の許可ルールに合わないものをすべてブロックする。
  # 未設定なら全体を通す（二要素認証とレート制限で守る）
  default_action {
    dynamic "allow" {
      for_each = local.waf_admin_ip_enabled ? [] : [1]
      content {}
    }
    dynamic "block" {
      for_each = local.waf_admin_ip_enabled ? [1] : []
      content {}
    }
  }

  # 1. レート制限（管理画面はログインの総当たりを早めに止めたいので、全体より厳しい値）。
  #    許可ルールで評価が終わる前に数えるため、いちばん先に置く
  rule {
    name     = "rate-limit"
    priority = 10
    action {
      block {}
    }
    statement {
      rate_based_statement {
        limit                 = var.waf_admin_rate_limit
        aggregate_key_type    = "IP"
        evaluation_window_sec = 300
      }
    }
    visibility_config {
      cloudwatch_metrics_enabled = true
      metric_name                = "${var.project}-admin-rate"
      sampled_requests_enabled   = true
    }
  }

  # 2. AWS マネージドルール（コアルール）。許可ルールより先に評価する。
  #    SizeRestrictions_BODY（本文 8KB 超）は、イベント画像のアップロードやフォーム送信を止めてしまうので、
  #    WAF_COUNT_MODE=false にした後も検知のみにする（管理画面は IP 制限と二要素認証で守る）
  rule {
    name     = "AWSManagedRulesCommonRuleSet"
    priority = 20
    override_action {
      dynamic "count" {
        for_each = var.waf_managed_rules_count_mode ? [1] : []
        content {}
      }
      dynamic "none" {
        for_each = var.waf_managed_rules_count_mode ? [] : [1]
        content {}
      }
    }
    statement {
      managed_rule_group_statement {
        vendor_name = "AWS"
        name        = "AWSManagedRulesCommonRuleSet"

        rule_action_override {
          name = "SizeRestrictions_BODY"
          action_to_use {
            count {}
          }
        }
      }
    }
    visibility_config {
      cloudwatch_metrics_enabled = true
      metric_name                = "${var.project}-admin-common"
      sampled_requests_enabled   = true
    }
  }

  # 3. 許可する送信元 IP（IPv4）。IP セットだけで判定し、ヘッダーは見ない
  dynamic "rule" {
    for_each = local.waf_admin_v4_enabled ? [1] : []
    content {
      name     = "admin-allow-ipv4"
      priority = 30
      action {
        allow {}
      }
      statement {
        ip_set_reference_statement {
          arn = aws_wafv2_ip_set.admin_v4[0].arn
        }
      }
      visibility_config {
        cloudwatch_metrics_enabled = true
        metric_name                = "${var.project}-admin-allow-ipv4"
        sampled_requests_enabled   = true
      }
    }
  }

  # 4. 許可する送信元 IP（IPv6）。自宅回線は IPv6 のプレフィックス（/64 など）で登録する
  dynamic "rule" {
    for_each = local.waf_admin_v6_enabled ? [1] : []
    content {
      name     = "admin-allow-ipv6"
      priority = 40
      action {
        allow {}
      }
      statement {
        ip_set_reference_statement {
          arn = aws_wafv2_ip_set.admin_v6[0].arn
        }
      }
      visibility_config {
        cloudwatch_metrics_enabled = true
        metric_name                = "${var.project}-admin-allow-ipv6"
        sampled_requests_enabled   = true
      }
    }
  }

  visibility_config {
    cloudwatch_metrics_enabled = true
    metric_name                = "${var.project}-admin"
    sampled_requests_enabled   = true
  }
}

resource "aws_wafv2_web_acl" "front" {
  count    = local.custom_domain ? 1 : 0
  provider = aws.us_east_1
  name     = "${var.project}-front"
  scope    = "CLOUDFRONT"

  default_action {
    allow {}
  }

  rule {
    name     = "AWSManagedRulesCommonRuleSet"
    priority = 10
    override_action {
      dynamic "count" {
        for_each = var.waf_managed_rules_count_mode ? [1] : []
        content {}
      }
      dynamic "none" {
        for_each = var.waf_managed_rules_count_mode ? [] : [1]
        content {}
      }
    }
    statement {
      managed_rule_group_statement {
        vendor_name = "AWS"
        name        = "AWSManagedRulesCommonRuleSet"
      }
    }
    visibility_config {
      cloudwatch_metrics_enabled = true
      metric_name                = "${var.project}-front-common"
      sampled_requests_enabled   = true
    }
  }

  rule {
    name     = "rate-limit"
    priority = 20
    action {
      block {}
    }
    statement {
      rate_based_statement {
        limit                 = var.waf_rate_limit
        aggregate_key_type    = "IP"
        evaluation_window_sec = 300
      }
    }
    visibility_config {
      cloudwatch_metrics_enabled = true
      metric_name                = "${var.project}-front-rate"
      sampled_requests_enabled   = true
    }
  }

  visibility_config {
    cloudwatch_metrics_enabled = true
    metric_name                = "${var.project}-front"
    sampled_requests_enabled   = true
  }
}
