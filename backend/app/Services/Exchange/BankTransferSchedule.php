<?php

namespace App\Services\Exchange;

use Carbon\CarbonInterface;

/**
 * 銀行振込の日程（利用規約13条6項、機能仕様 7.3）。申請は毎月末日で締め、翌月末日から5営業日以内に振り込む。
 * 営業日（祝日）は数えず、会員には「翌月末日から5営業日以内」と出す。
 */
class BankTransferSchedule
{
    /**
     * @return array{closing_on: string, pay_from: string, label: string}
     */
    public static function forRequestedAt(CarbonInterface $requestedAt): array
    {
        $at = $requestedAt->copy()->timezone(config('app.timezone'));
        $closing = $at->copy()->endOfMonth();
        $payFrom = $at->copy()->startOfMonth()->addMonthNoOverflow()->endOfMonth();

        return [
            'closing_on' => $closing->toDateString(),
            'pay_from' => $payFrom->toDateString(),
            'label' => $closing->format('Y年n月').'末締め・'.$payFrom->format('Y年n月j日').'から5営業日以内にお振込み',
        ];
    }
}
