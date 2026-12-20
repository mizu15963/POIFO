<?php

namespace Tests\Feature;

use App\Jobs\IssueDigitalGift;
use App\Jobs\QueueHeartbeat;
use App\Services\Monitoring\CloudWatchMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

// 外部監視の合図（機能仕様 11.3）。実際の CloudWatch には繋がず、送る内容だけ確かめる
class MonitoringHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{Namespace: string, MetricData: list<array<string, mixed>>}> */
    private array $sent = [];

    private function fakeCloudWatch(bool $fail = false): void
    {
        $this->app->instance(CloudWatchMetrics::class, new class($this->sent, $fail) extends CloudWatchMetrics
        {
            public function __construct(private array &$sent, private bool $fail) {}

            public function put(string $namespace, array $metricData): void
            {
                if ($this->fail) {
                    throw new RuntimeException('AccessDenied');
                }
                $this->sent[] = ['Namespace' => $namespace, 'MetricData' => $metricData];
            }
        });
    }

    public function test_heartbeat_sends_metrics_and_queues_a_beat_per_queue(): void
    {
        config(['poifo.monitor.enabled' => true, 'poifo.monitor.namespace' => 'poifo', 'poifo.monitor.gift_queue' => true]);
        $this->fakeCloudWatch();
        Queue::fake();

        $this->artisan('monitor:heartbeat')->assertSuccessful();

        $this->assertSame('poifo', $this->sent[0]['Namespace']);
        $names = array_column($this->sent[0]['MetricData'], 'MetricName');
        $this->assertContains('Heartbeat', $names);
        $this->assertContains('DiskFreePercent', $names);
        Queue::assertPushed(QueueHeartbeat::class, fn ($job) => $job->queueName === 'default');
        Queue::assertPushedOn(IssueDigitalGift::QUEUE, QueueHeartbeat::class);
    }

    public function test_gift_queue_can_be_left_out(): void
    {
        config(['poifo.monitor.enabled' => true, 'poifo.monitor.gift_queue' => false]);
        $this->fakeCloudWatch();
        Queue::fake();

        $this->artisan('monitor:heartbeat')->assertSuccessful();

        Queue::assertPushed(QueueHeartbeat::class, 1);
    }

    public function test_worker_beat_is_sent_with_the_queue_name(): void
    {
        config(['poifo.monitor.enabled' => true]);
        $this->fakeCloudWatch();

        QueueHeartbeat::dispatchSync(IssueDigitalGift::QUEUE);

        $metric = $this->sent[0]['MetricData'][0];
        $this->assertSame('QueueHeartbeat', $metric['MetricName']);
        $this->assertSame([['Name' => 'Queue', 'Value' => 'digital-gift']], $metric['Dimensions']);
    }

    public function test_nothing_is_sent_when_disabled(): void
    {
        config(['poifo.monitor.enabled' => false]);
        $this->fakeCloudWatch();
        Queue::fake();

        $this->artisan('monitor:heartbeat')->assertSuccessful();

        $this->assertSame([], $this->sent);
    }

    public function test_failure_to_send_does_not_break_the_app(): void
    {
        config(['poifo.monitor.enabled' => true]);
        $this->fakeCloudWatch(fail: true);
        Queue::fake();

        $this->artisan('monitor:heartbeat')->assertSuccessful();
        Queue::assertPushed(QueueHeartbeat::class);
    }
}
