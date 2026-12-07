<?php

declare(strict_types=1);

namespace Prometheus\Storage;

use PHPUnit\Framework\TestCase;
use Prometheus\CollectorRegistry;
use Prometheus\Histogram;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\RedisClients\RedisClient;

class RedisHistogramAggregationTest extends TestCase
{
    public function testAggregatedSeriesUsesOneEvalAndPreservesEncodedBucketTypes(): void
    {
        $client = $this->createMock(RedisClient::class);
        $storage = new class ($client) extends AbstractRedis {
            public function __construct(RedisClient $client)
            {
                $this->redis = $client;
            }
        };
        $meta = $this->metadata();

        $client->expects(self::once())->method('ensureOpenConnection');
        $client->expects(self::once())->method('eval')->with(
            self::isType('string'),
            [
                'PROMETHEUS_:histogram:batch_duration',
                'PROMETHEUS_histogram_METRIC_KEYS',
                json_encode(['b' => 'sum', 'labelValues' => ['/']]),
                8.0,
                json_encode($meta),
                3,
                json_encode(['b' => 0.5, 'labelValues' => ['/']]),
                2,
                json_encode(['b' => 2, 'labelValues' => ['/']]),
                1,
                json_encode(['b' => '+Inf', 'labelValues' => ['/']]),
                1,
            ],
            2
        );

        $storage->updateHistogramAggregated($meta, ['/'], 8.0, [[0.5, 2], [2, 1], ['+Inf', 1]]);
    }

    public function testEmptyBatchDoesNotConnectOrCreateAnEmptyMetric(): void
    {
        $client = $this->createMock(RedisClient::class);
        $client->expects(self::never())->method('ensureOpenConnection');
        $client->expects(self::never())->method('eval');
        $storage = new class ($client) extends AbstractRedis {
            public function __construct(RedisClient $client)
            {
                $this->redis = $client;
            }
        };

        $storage->updateHistogramAggregated($this->metadata(), ['/'], 0.0, []);
    }

    /**
     * @dataProvider clients
     */
    public function testImmediateAndAggregatedExportsAreEquivalent(string $driver): void
    {
        if ($driver === 'phpredis' && ! extension_loaded('redis')) {
            self::markTestSkipped('Requires Redis extension');
        }

        if ($driver === 'phpredis') {
            $connection = new \Redis();
            $connection->connect(REDIS_HOST);
            $connection->setOption(\Redis::OPT_PREFIX, 'histogram-batch-test:');
            $storage = Redis::fromExistingConnection($connection);
        } else {
            $storage = new \Prometheus\Storage\Predis(['host' => REDIS_HOST], ['prefix' => 'histogram-batch-test:']);
        }

        $storage->wipeStorage();
        $registry = new CollectorRegistry($storage, false);
        $histogram = $registry->getOrRegisterHistogram('batch', 'duration', 'Duration', ['route'], [0.5, 2]);

        foreach ([0.25, 0.5, 2, 5.25] as $value) {
            $histogram->observe($value, ['/']);
        }

        $renderer = new RenderTextFormat();
        $expected = $renderer->render($registry->getMetricFamilySamples());
        $storage->wipeStorage();
        $storage->updateHistogramAggregated($this->metadata(), ['/'], 8.0, [[0.5, 2], [2, 1], ['+Inf', 1]]);
        self::assertSame($expected, $renderer->render($registry->getMetricFamilySamples()));

        $histogram->observe(0.5, ['/']);
        $mixed = $renderer->render($registry->getMetricFamilySamples());
        $storage->wipeStorage();
        foreach ([0.25, 0.5, 2, 5.25, 0.5] as $value) {
            $histogram->observe($value, ['/']);
        }
        self::assertSame($mixed, $renderer->render($registry->getMetricFamilySamples()));

        $storage->updateHistogramAggregated($this->metadata(), ['/other'], -0.25, [[0.5, 1]]);
        self::assertStringContainsString('batch_duration_count{route="/other"} 1', $renderer->render($registry->getMetricFamilySamples()));
        $storage->wipeStorage();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function clients(): array
    {
        return ['PHPRedis' => ['phpredis'], 'Predis' => ['predis']];
    }

    /**
     * @return mixed[]
     */
    private function metadata(): array
    {
        return ['name' => 'batch_duration', 'help' => 'Duration', 'type' => Histogram::TYPE, 'labelNames' => ['route'], 'buckets' => [0.5, 2]];
    }
}
