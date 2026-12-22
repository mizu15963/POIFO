<?php

namespace App\Services\AdTrack;

use App\Services\Alerts\AdminAlerter;
use App\Services\Conversions\PostbackAlerts;
use App\Services\Conversions\RewardPostbackReceiver;

/**
 * AD.TRACK のキックバックを1件処理する（受信と、管理画面からの「処理失敗」の再処理で共通）。
 * パラメータには URL の末尾を _kind として入れておく。
 */
class KickbackReceiver extends RewardPostbackReceiver
{
    public function __construct(private KickbackHandler $handler, AdminAlerter $alerter, PostbackAlerts $alerts)
    {
        parent::__construct($alerter, $alerts);
    }

    protected function provider(): string
    {
        return KickbackHandler::PROVIDER;
    }

    protected function cvIdParam(): string
    {
        return 'cv_id';
    }

    protected function handle(array $params): array
    {
        return $this->handler->handle($params);
    }
}
