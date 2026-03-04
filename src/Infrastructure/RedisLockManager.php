<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Contract\LockManagerInterface;
use Redis;

final readonly class RedisLockManager implements LockManagerInterface
{
    public function __construct(
        private Redis $redis,
        private string $prefix = 'event_loader:',
    ) {
    }

    public function acquireLock(string $key, int $ttlMs): bool
    {
        $lockKey = $this->prefix . 'lock:' . $key;

        $acquired = $this->redis->set($lockKey, '1', ['NX', 'PX' => $ttlMs]);

        return $acquired === true;
    }

    public function releaseLock(string $key): void
    {
        $lockKey = $this->prefix . 'lock:' . $key;

        $this->redis->del($lockKey);
    }

    public function getLastRequestTime(string $sourceKey): float
    {
        $key = $this->prefix . 'last_request:' . $sourceKey;
        $value = $this->redis->get($key);

        return $value !== false ? (float) $value : 0.0;
    }

    public function setLastRequestTime(string $sourceKey, float $time): void
    {
        $key = $this->prefix . 'last_request:' . $sourceKey;

        $this->redis->set($key, (string) $time);
    }
}
