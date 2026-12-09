<?php

namespace App\DTOs\Grading;

final readonly class GradingCircuitPermit
{
    public function __construct(
        public bool $allowed,
        public string $state,
        public int $generation,
        public int $sequence = 0,
        public ?string $probeToken = null,
        public int $retryAfterSeconds = 0,
    ) {}
}
