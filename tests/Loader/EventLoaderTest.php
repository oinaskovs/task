<?php

declare(strict_types=1);

namespace App\Tests\Loader;

use App\Contract\Event;
use App\Contract\EventSourceInterface;
use App\Contract\EventStorageInterface;
use App\Contract\LockManagerInterface;
use App\Loader\EventLoader;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class EventLoaderTest extends TestCase
{
    private EventSourceInterface&MockObject $source;
    private EventStorageInterface&MockObject $storage;
    private LockManagerInterface&MockObject $lockManager;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->source = $this->createMock(EventSourceInterface::class);
        $this->source->method('getName')->willReturn('test-source');

        $this->storage = $this->createMock(EventStorageInterface::class);
        $this->lockManager = $this->createMock(LockManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function createLoader(?array $sources = null): EventLoader
    {
        return new EventLoader(
            $sources ?? [$this->source],
            $this->storage,
            $this->lockManager,
            $this->logger,
        );
    }

    private function withLockAcquired(): void
    {
        $this->lockManager->method('acquireLock')->willReturn(true);
        $this->lockManager->method('getLastRequestTime')->willReturn(0.0);
    }

    // happy path

    public function testFetchesAndStoresEvents(): void
    {
        $events = [
            new Event(1, 'test-source', ['type' => 'click']),
            new Event(2, 'test-source', ['type' => 'view']),
        ];

        $this->withLockAcquired();
        $this->storage->method('getLastEventId')->with('test-source')->willReturn(0);

        $this->source->expects($this->once())
            ->method('fetchEvents')
            ->with(0, EventLoader::BATCH_SIZE)
            ->willReturn($events);

        $this->storage->expects($this->once())
            ->method('store')
            ->with('test-source', $events);

        $result = $this->createLoader()->processSource($this->source);
        $this->assertTrue($result);
    }

    public function testPassesCursorFromStorageToSource(): void
    {
        $this->withLockAcquired();
        $this->storage->method('getLastEventId')->with('test-source')->willReturn(42);

        $this->source->expects($this->once())
            ->method('fetchEvents')
            ->with(42, EventLoader::BATCH_SIZE)
            ->willReturn([]);

        $this->createLoader()->processSource($this->source);
    }

    public function testDoesNotStoreWhenNoEventsReturned(): void
    {
        $this->withLockAcquired();
        $this->storage->method('getLastEventId')->willReturn(5);
        $this->source->method('fetchEvents')->willReturn([]);

        $this->storage->expects($this->never())->method('store');

        $result = $this->createLoader()->processSource($this->source);
        $this->assertTrue($result);
    }

    // locking

    public function testSkipsSourceWhenLockNotAcquired(): void
    {
        $this->lockManager->method('acquireLock')->willReturn(false);

        $this->source->expects($this->never())->method('fetchEvents');
        $this->storage->expects($this->never())->method('store');

        $result = $this->createLoader()->processSource($this->source);
        $this->assertFalse($result);
    }

    public function testReleasesLockAfterSuccessfulProcessing(): void
    {
        $this->withLockAcquired();
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')->willReturn([]);

        $this->lockManager->expects($this->once())
            ->method('releaseLock')
            ->with('source:test-source');

        $this->createLoader()->processSource($this->source);
    }

    public function testReleasesLockAfterFetchFailure(): void
    {
        $this->withLockAcquired();
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')
            ->willThrowException(new \RuntimeException('timeout'));

        $this->lockManager->expects($this->once())
            ->method('releaseLock')
            ->with('source:test-source');

        $this->createLoader()->processSource($this->source);
    }

    // error handling

    public function testLogsWarningOnFetchError(): void
    {
        $this->withLockAcquired();
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')
            ->willThrowException(new \RuntimeException('Connection refused'));

        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('Failed to fetch events'),
                $this->callback(fn(array $ctx) => $ctx['source'] === 'test-source'
                    && $ctx['error'] === 'Connection refused'),
            );

        $this->storage->expects($this->never())->method('store');

        $this->createLoader()->processSource($this->source);
    }

    public function testRecordsRequestTimeEvenOnFetchFailure(): void
    {
        $this->withLockAcquired();
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')
            ->willThrowException(new \RuntimeException('error'));

        $this->lockManager->expects($this->once())
            ->method('setLastRequestTime')
            ->with('test-source', $this->anything());

        $this->createLoader()->processSource($this->source);
    }

    public function testContinuesWithNextSourceAfterOneFails(): void
    {
        $failingSource = $this->createMock(EventSourceInterface::class);
        $failingSource->method('getName')->willReturn('failing');
        $failingSource->method('fetchEvents')
            ->willThrowException(new \RuntimeException('down'));

        $healthySource = $this->createMock(EventSourceInterface::class);
        $healthySource->method('getName')->willReturn('healthy');
        $healthySource->expects($this->once())
            ->method('fetchEvents')
            ->willReturn([new Event(1, 'healthy', [])]);

        $this->lockManager->method('acquireLock')->willReturn(true);
        $this->lockManager->method('getLastRequestTime')->willReturn(0.0);
        $this->storage->method('getLastEventId')->willReturn(0);

        $this->storage->expects($this->once())
            ->method('store')
            ->with('healthy', $this->anything());

        $this->createLoader([$failingSource, $healthySource])->tick();
    }

    // rate limiting

    public function testEnforcesRateLimitBetweenRequests(): void
    {
        $recentTime = microtime(true) - 0.05; // 50ms ago

        $this->lockManager->method('acquireLock')->willReturn(true);
        $this->lockManager->method('getLastRequestTime')->willReturn($recentTime);
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')->willReturn([]);

        $start = microtime(true);
        $this->createLoader()->processSource($this->source);
        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertGreaterThan(100, $elapsedMs, 'Should sleep for remaining rate limit window');
    }

    // multi-batch fetching

    public function testContinuesFetchingWhenBatchIsFull(): void
    {
        $fullBatch = array_map(
            fn(int $i) => new Event($i, 'test-source', ['n' => $i]),
            range(1, EventLoader::BATCH_SIZE),
        );
        $partialBatch = [new Event(EventLoader::BATCH_SIZE + 1, 'test-source', [])];

        $this->lockManager->method('acquireLock')->willReturn(true);
        $this->lockManager->method('getLastRequestTime')->willReturn(0.0);

        $this->storage->method('getLastEventId')
            ->willReturnOnConsecutiveCalls(0, EventLoader::BATCH_SIZE);

        $this->source->expects($this->exactly(2))
            ->method('fetchEvents')
            ->willReturnOnConsecutiveCalls($fullBatch, $partialBatch);

        $this->storage->expects($this->exactly(2))->method('store');

        $this->createLoader()->processSource($this->source);
    }

    public function testEnforcesRateLimitBetweenBatches(): void
    {
        $fullBatch = array_map(
            fn(int $i) => new Event($i, 'test-source', []),
            range(1, EventLoader::BATCH_SIZE),
        );

        $this->lockManager->method('acquireLock')->willReturn(true);
        $this->lockManager->method('getLastRequestTime')->willReturn(0.0);
        $this->storage->method('getLastEventId')->willReturn(0);

        $this->source->method('fetchEvents')
            ->willReturnOnConsecutiveCalls($fullBatch, []);

        $this->lockManager->expects($this->exactly(2))
            ->method('getLastRequestTime');

        $this->createLoader()->processSource($this->source);
    }

    // Tick / run loop

    public function testEachSourceGetsItsOwnCursor(): void
    {
        $sourceA = $this->createMock(EventSourceInterface::class);
        $sourceA->method('getName')->willReturn('source-a');

        $sourceB = $this->createMock(EventSourceInterface::class);
        $sourceB->method('getName')->willReturn('source-b');

        $this->lockManager->method('acquireLock')->willReturn(true);
        $this->lockManager->method('getLastRequestTime')->willReturn(0.0);

        $this->storage->method('getLastEventId')
            ->willReturnMap([['source-a', 10], ['source-b', 99]]);

        $sourceA->expects($this->once())->method('fetchEvents')
            ->with(10, EventLoader::BATCH_SIZE)->willReturn([]);
        $sourceB->expects($this->once())->method('fetchEvents')
            ->with(99, EventLoader::BATCH_SIZE)->willReturn([]);

        $this->createLoader([$sourceA, $sourceB])->tick();
    }

    public function testRunLoopsUntilStopped(): void
    {
        $tickCount = 0;
        $loader = $this->createLoader();

        $this->lockManager->method('acquireLock')->willReturn(true);
        $this->lockManager->method('getLastRequestTime')->willReturn(0.0);
        $this->storage->method('getLastEventId')->willReturn(0);

        $this->source->method('fetchEvents')
            ->willReturnCallback(function () use (&$tickCount, $loader): array {
                $tickCount++;
                if ($tickCount >= 3) {
                    $loader->stop();
                }
                return [];
            });

        $loader->run();

        $this->assertSame(3, $tickCount);
    }
}
