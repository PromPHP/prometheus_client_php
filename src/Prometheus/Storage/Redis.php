<?php

declare(strict_types=1);

namespace Prometheus\Storage;

use Prometheus\Exception\StorageException;
use Prometheus\Storage\RedisClients\PHPRedis;

class Redis extends AbstractRedis
{
    /**
     * @var mixed[]
     */
    private static $defaultOptions = [
        'host' => '127.0.0.1',
        'port' => 6379,
        'timeout' => 0.1,
        'read_timeout' => '10',
        'persistent_connections' => false,
        'password' => null,
        'user' => null,
    ];

    /**
     * @var mixed[]
     */
    private $options = [];

    private bool $batching = false;

    /**
     * Redis constructor.
     *
     * @param  mixed[]  $options
     */
    public function __construct(array $options = [])
    {
        $this->options = array_merge(self::$defaultOptions, $options);
        $this->redis = PHPRedis::create($this->options);
    }

    /**
     * @throws StorageException
     */
    public static function fromExistingConnection(\Redis $redis): self
    {
        if ($redis->isConnected() === false) {
            throw new StorageException('Connection to Redis server not established');
        }

        $self = new self();
        $self->redis = PHPRedis::fromExistingConnection($redis, self::$defaultOptions);

        return $self;
    }

    /**
     * @param  mixed[]  $options
     */
    public static function setDefaultOptions(array $options): void
    {
        self::$defaultOptions = array_merge(self::$defaultOptions, $options);
    }

    /**
     * Pipeline counter, gauge and histogram updates on an exclusively owned connection.
     * The batch is not atomic and must not be retried after an uncertain failure.
     */
    public function batch(callable $callback): void
    {
        $this->assertNotBatching();

        if (! $this->redis instanceof PHPRedis) {
            throw new \LogicException('Batching requires the PHPRedis client');
        }

        $this->batching = true;

        try {
            $this->redis->pipeline(function () use ($callback): void {
                $callback($this);
            });
        } finally {
            $this->batching = false;
        }
    }

    public function collect(bool $sortMetrics = true): array
    {
        $this->assertNotBatching();

        return parent::collect($sortMetrics);
    }

    public function wipeStorage(): void
    {
        $this->assertNotBatching();
        parent::wipeStorage();
    }

    /**
     * @param mixed[] $data
     */
    public function updateSummary(array $data): void
    {
        $this->assertNotBatching();
        parent::updateSummary($data);
    }

    private function assertNotBatching(): void
    {
        if ($this->batching) {
            throw new \LogicException('Nested batches, collection, wiping and summaries are not supported inside a Redis batch');
        }
    }
}
