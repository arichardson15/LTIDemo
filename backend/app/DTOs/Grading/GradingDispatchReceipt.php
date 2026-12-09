<?php

namespace App\DTOs\Grading;

final readonly class GradingDispatchReceipt
{
    public function __construct(
        public string $dispatchId,
        public string $cycleId,
        public string $transport,
        public int $transportGeneration,
        public int $dispatchGeneration,
        public ?int $databaseQueueId,
    ) {}
}
