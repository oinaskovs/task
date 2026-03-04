<?php

declare(strict_types=1);

namespace App\Contract;

final readonly class Event
{
    public function __construct(
        public int    $id,
        public string $sourceId,
        public array  $payload,
    ) {
    }
}
