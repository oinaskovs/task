<?php

declare(strict_types=1);

namespace App\Contract;

interface LockManagerInterface
{
    public function acquireLock(string $key, int $ttlMs): bool;

    public function releaseLock(string $key): void;

    public function getLastRequestTime(string $sourceKey): float;

    public function setLastRequestTime(string $sourceKey, float $time): void;
}
