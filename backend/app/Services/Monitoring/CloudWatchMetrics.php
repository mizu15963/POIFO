<?php

namespace App\Services\Monitoring;

use Aws\CloudWatch\CloudWatchClient;

/**
 * CloudWatch にカスタムメトリクスを送る（外部監視の合図）。テストではコンテナで差し替え、実際の AWS には繋がない。
 */
class CloudWatchMetrics
{
    /** @param list<array<string, mixed>> $metricData */
    public function put(string $namespace, array $metricData): void
    {
        $config = ['region' => (string) config('poifo.monitor.region'), 'version' => 'latest'];
        if (config('poifo.monitor.key')) {
            $config['credentials'] = ['key' => config('poifo.monitor.key'), 'secret' => config('poifo.monitor.secret')];
        }

        (new CloudWatchClient($config))->putMetricData(['Namespace' => $namespace, 'MetricData' => $metricData]);
    }
}
