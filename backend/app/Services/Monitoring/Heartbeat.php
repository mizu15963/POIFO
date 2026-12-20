<?php

namespace App\Services\Monitoring;

use App\Jobs\IssueDigitalGift;
use App\Jobs\QueueHeartbeat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 外部監視の合図（CloudWatch のカスタムメトリクス）。terraform/app/monitoring.tf のアラームが、合図が途絶えたら管理者にメールする。
 *
 * 管理者メール（AdminAlerter）はキュー経由なので DB やワーカーが止まると届かない。こちらは「合図が来ない」ことを
 * AWS 側で検知するので、サーバ・DB・cron・ワーカーのどれが止まっても気づける（機能仕様 11.3）。
 *
 * - Heartbeat: 5分ごとの定期処理で DB に問い合わせられたら 1
 * - DiskFreePercent: アプリを置いたディスクの空き（%）
 * - QueueHeartbeat: キューごと（Queue=default / digital-gift）に、ワーカーが合図のジョブを処理したら 1
 */
class Heartbeat
{
    public const METRIC_HEARTBEAT = 'Heartbeat';

    public const METRIC_DISK_FREE = 'DiskFreePercent';

    public const METRIC_QUEUE = 'QueueHeartbeat';

    public static function enabled(): bool
    {
        return (bool) config('poifo.monitor.enabled');
    }

    /** 定期処理から呼ぶ。DB に問い合わせ、合図を送り、各キューに合図のジョブを入れる */
    public function beat(): void
    {
        // DB に繋がらなければここで例外になり、合図が送られない（＝アラーム）
        DB::select('select 1');

        $metrics = [[self::METRIC_HEARTBEAT, 1.0, []]];
        $free = $this->diskFreePercent();
        if ($free !== null) {
            $metrics[] = [self::METRIC_DISK_FREE, $free, []];
        }
        $this->put($metrics);

        QueueHeartbeat::dispatch('default');
        if (config('poifo.monitor.gift_queue')) {
            QueueHeartbeat::dispatch(IssueDigitalGift::QUEUE)->onQueue(IssueDigitalGift::QUEUE);
        }
    }

    /** ワーカーが合図のジョブを処理したときに呼ぶ */
    public function queueBeat(string $queue): void
    {
        $this->put([[self::METRIC_QUEUE, 1.0, ['Queue' => $queue]]]);
    }

    private function diskFreePercent(): ?float
    {
        $total = @disk_total_space(base_path());
        $free = @disk_free_space(base_path());

        return $total ? round($free / $total * 100, 1) : null;
    }

    /** @param list<array{0: string, 1: float, 2: array<string, string>}> $metrics */
    private function put(array $metrics): void
    {
        if (! self::enabled()) {
            return;
        }

        try {
            app(CloudWatchMetrics::class)->put((string) config('poifo.monitor.namespace'), array_map(fn (array $m) => [
                'MetricName' => $m[0],
                'Value' => $m[1],
                'Unit' => $m[0] === self::METRIC_DISK_FREE ? 'Percent' : 'Count',
                'Dimensions' => array_map(fn ($k, $v) => ['Name' => $k, 'Value' => $v], array_keys($m[2]), $m[2]),
            ], $metrics));
        } catch (Throwable $e) {
            // 送れなくてもアプリは止めない。合図が届かないのでアラームで気づける
            Log::warning('Failed to send monitoring heartbeat', ['message' => $e->getMessage()]);
        }
    }
}
