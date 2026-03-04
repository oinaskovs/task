<?php

declare(strict_types=1);

namespace App\Contract;

interface EventSourceInterface
{
    public function getName(): string;

    /** @return array<Event> */
    public function fetchEvents(int $afterId, int $limit): array;
}
