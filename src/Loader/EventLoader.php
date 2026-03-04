<?php

declare(strict_types=1);

namespace App\Loader;

use App\Contract\EventSourceInterface;
use App\Contract\EventStorageInterface;
use App\Contract\LockManagerInterface;
use Psr\Log\LoggerInterface;

final class EventLoader
{
    public const int BATCH_SIZE = 1000;
    private const int RATE_LIMIT_MS = 200;
    private const int LOCK_TTL_MS = 30_000;
    private const int IDLE_SLEEP_US = 50_000; // 50ms

    private bool $running = true;

    /** @param array<EventSourceInterface> $sources */
    public function __construct(
        private readonly array $sources,
        private readonly EventStorageInterface $storage,
        private readonly LockManagerInterface $lockManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function run(): void
    {
        $this->running = true;

        while ($this->running) {
            if (!$this->tick()) {
                usleep(self::IDLE_SLEEP_US);
            }
        }
    }

    public function stop(): void
    {
        $this->running = false;
    }

    /**
     * Execute a single round-robin pass over all sources.
     * Returns true if at least one source was processed.
     */
    public function tick(): bool
    {
        $anyProcessed = false;

        foreach ($this->sources as $source) {
            if ($this->processSource($source)) {
                $anyProcessed = true;
            }
        }

        return $anyProcessed;
    }

    /**
     * Process a single source. Returns true if the source was actually processed.
     */
    public function processSource(EventSourceInterface $source): bool
    {
        $lockKey = 'source:' . $source->getName();

        if (!$this->lockManager->acquireLock($lockKey, self::LOCK_TTL_MS)) {
            return false;
        }

        try {
            $this->loadEvents($source);

            return true;
        } finally {
            $this->lockManager->releaseLock($lockKey);
        }
    }

    /**
     * Fetch events in batches until the source is pulled (batch < BATCH_SIZE).
     * Respects rate limiting between each batch request.
     */
    private function loadEvents(EventSourceInterface $source): void
    {
        $sourceName = $source->getName();

        do {
            $this->enforceRateLimit($sourceName);

            $cursor = $this->storage->getLastEventId($sourceName);

            try {
                $events = $source->fetchEvents($cursor, self::BATCH_SIZE);
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to fetch events from source {source}: {error}', [
                    'source' => $sourceName,
                    'error' => $e->getMessage(),
                ]);

                return;
            } finally {
                $this->lockManager->setLastRequestTime($sourceName, microtime(true));
            }

            if (!empty($events)) {
                $this->storage->store($sourceName, $events);
            }
        } while (count($events) >= self::BATCH_SIZE);
    }

    private function enforceRateLimit(string $sourceName): void
    {
        $lastRequestTime = $this->lockManager->getLastRequestTime($sourceName);

        if ($lastRequestTime <= 0.0) {
            return;
        }

        $elapsedMs = (microtime(true) - $lastRequestTime) * 1000;
        $remainingMs = self::RATE_LIMIT_MS - $elapsedMs;

        if ($remainingMs > 0) {
            usleep((int) ($remainingMs * 1000));
        }
    }
}
