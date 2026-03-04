<?php

declare(strict_types=1);

namespace App\Contract;

interface EventStorageInterface
{
    /** @param array<Event> $events */
    public function store(string $sourceName, array $events): void;

    public function getLastEventId(string $sourceName): int;
}
