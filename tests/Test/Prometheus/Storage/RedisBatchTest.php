<?php

declare(strict_types=1);

namespace Prometheus\Storage;

use LogicException;
use PHPUnit\Framework\TestCase;
use Prometheus\CollectorRegistry;
use Prometheus\Exception\StorageException;
use Prometheus\RenderTextFormat;
use RuntimeException;

/**
 * @requires extension redis
 */
class RedisBatchTest extends TestCase
{
    private \Redis $connection;
    private Redis $storage;

    protected function setUp(): void
    {
        $this->connection = new \Redis();
        $this->connection->connect(REDIS_HOST);
        $this->connection->setOption(\Redis::OPT_PREFIX, 'batch-test:');
        $this->storage = Redis::fromExistingConnection($this->connection);
        $this->storage->wipeStorage();
    }

    public function testBatchedExportMatchesOrderedImmediateUpdates(): void
    {
        $registry = new CollectorRegistry($this->storage, false);
        $update = function () use ($registry): void {
            $counter = $registry->getOrRegisterCounter('batch', 'count', 'Count', ['route']);
            $counter->incBy(0.5, ['/']);
            $counter->incBy(2.0, ['/']);
            $gauge = $registry->getOrRegisterGauge('batch', 'gauge', 'Gauge');
            $gauge->set(8);
            $gauge->incBy(2);
            $gauge->set(3);
            $gauge->decBy(0.5);
            $histogram = $registry->getOrRegisterHistogram('batch', 'duration', 'Duration', ['route'], [1, 5]);
            $histogram->observe(1, ['/']);
            $histogram->observe(3, ['/']);
            $histogram->observe(8, ['/other']);
        };

        $update();
        $renderer = new RenderTextFormat();
        $expected = $renderer->render($registry->getMetricFamilySamples());
        $this->storage->wipeStorage();
        $this->storage->batch($update);

        self::assertSame($expected, $renderer->render($registry->getMetricFamilySamples()));
        $this->storage->batch(function (): void {
        });
        self::assertSame($expected, $renderer->render($registry->getMetricFamilySamples()));
    }

    public function testCallbackFailureDiscardsQueuedUpdatesAndAllowsAnotherBatch(): void
    {
        $registry = new CollectorRegistry($this->storage, false);
        $counter = $registry->getOrRegisterCounter('batch', 'count', 'Count');

        try {
            $this->storage->batch(function () use ($counter): void {
                $counter->inc();
                throw new RuntimeException('callback failed');
            });
            self::fail('Expected callback exception');
        } catch (RuntimeException $exception) {
            self::assertSame('callback failed', $exception->getMessage());
        }

        self::assertSame([], $this->storage->collect());
        $this->storage->batch(fn () => $counter->inc());
        self::assertCount(1, $this->storage->collect());
    }

    public function testReadWipeSummaryAndNestedBatchAreRejected(): void
    {
        foreach (
            [
            fn () => $this->storage->collect(),
            fn () => $this->storage->wipeStorage(),
            fn () => $this->storage->updateSummary([]),
            fn () => $this->storage->batch(fn () => null),
            ] as $operation
        ) {
            try {
                $this->storage->batch($operation);
                self::fail('Expected unsupported operation exception');
            } catch (LogicException $exception) {
                self::assertStringContainsString('not supported', $exception->getMessage());
            }
        }

        self::assertSame(\Redis::ATOMIC, $this->connection->getMode());
    }

    public function testExistingTransactionIsNotDiscarded(): void
    {
        $this->connection->multi();

        try {
            $this->storage->batch(fn () => null);
            self::fail('Expected transaction exception');
        } catch (LogicException $exception) {
            self::assertSame(\Redis::MULTI, $this->connection->getMode());
        } finally {
            $this->connection->discard();
        }
    }

    public function testServerErrorsAreReportedWithoutReplayingTheBatch(): void
    {
        $this->connection->set('bad-type', 'string');

        $this->expectException(StorageException::class);

        $this->storage->batch(function (): void {
            $this->connection->eval("return redis.call('HSET', KEYS[1], 'field', 'value')", ['bad-type'], 1);
        });
    }

    public function testUncertainExecutionFailureIsNotRetried(): void
    {
        $connection = $this->createMock(\Redis::class);
        $connection->method('isConnected')->willReturn(true);
        $connection->method('getMode')->willReturn(\Redis::ATOMIC);
        $connection->expects(self::once())->method('multi')->with(\Redis::PIPELINE)->willReturn($connection);
        $connection->expects(self::once())->method('eval');
        $connection->expects(self::once())->method('exec')->willThrowException(new \RedisException('Connection lost'));
        $connection->expects(self::once())->method('discard');

        $storage = Redis::fromExistingConnection($connection);
        $counter = (new CollectorRegistry($storage, false))->getOrRegisterCounter('batch', 'count', 'Count');

        $this->expectException(\RedisException::class);
        $storage->batch(fn () => $counter->inc());
    }
}
