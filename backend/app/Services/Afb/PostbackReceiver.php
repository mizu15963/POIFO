<?php

namespace App\Services\Afb;

use App\Services\Alerts\AdminAlerter;
use App\Services\Conversions\PostbackAlerts;
use App\Services\Conversions\RewardPostbackReceiver;

/** afb のポストバックを1件処理する（受信と、管理画面からの「処理失敗」の再処理で共通） */
class PostbackReceiver extends RewardPostbackReceiver
{
    public function __construct(private PostbackHandler $handler, AdminAlerter $alerter, PostbackAlerts $alerts)
    {
        parent::__construct($alerter, $alerts);
    }

    protected function provider(): string
    {
        return PostbackHandler::PROVIDER;
    }

    protected function cvIdParam(): string
    {
        return 'u';
    }

    protected function handle(array $params): array
    {
        return $this->handler->handle($params);
    }
}
