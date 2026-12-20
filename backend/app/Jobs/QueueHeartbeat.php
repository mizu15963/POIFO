<?php

namespace App\Jobs;

use App\Services\Monitoring\Heartbeat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * キューのワーカーが動いているかの合図（外部監視。App\Services\Monitoring\Heartbeat）。
 * ワーカーが止まっていると処理されず合図が途絶えるので、CloudWatch のアラームで気づける。
 */
class QueueHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** ワーカーが止まっている間に合図のジョブが積み上がらないよう、キューごとに1件だけ待たせる */
    public int $uniqueFor = 3600;

    public function __construct(public string $queueName) {}

    public function uniqueId(): string
    {
        return $this->queueName;
    }

    public function handle(Heartbeat $heartbeat): void
    {
        $heartbeat->queueBeat($this->queueName);
    }
}
