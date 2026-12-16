<?php

namespace App\Jobs;

use App\Services\DigitalGift\GiftIssuer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * 承認済みの申請のデジタルギフトを発行する（機能仕様 7.7）。
 *
 * `digital-gift` キューに入れる。このキューは先方に登録した固定IPの台（1台目）だけが処理する
 * （/etc/poifo/server.env の DIGITAL_GIFT_WORKER=true の台で poifo-queue-gift が動く）。
 * 発行できなかったときはジョブ自体はやり直さず、30分ごとの digital-gift:issue-pending が入れ直す。
 */
class IssueDigitalGift implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const QUEUE = 'digital-gift';

    public int $tries = 1;

    /** 発行 API（最大60秒）＋照会 API のぶん */
    public int $timeout = 150;

    /** 同じ申請のジョブを重ねて入れない（キューで待っている間） */
    public int $uniqueFor = 1800;

    public function __construct(public int $withdrawalRequestId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return (string) $this->withdrawalRequestId;
    }

    public function handle(GiftIssuer $issuer): void
    {
        $issuer->issue($this->withdrawalRequestId);
    }
}
