<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

class GradingTransportState
{
    /**
     * @return array{transport: string, generation: int}
     */
    public function lockConfigured(): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Grading transport state must be read inside the authoritative transaction.');
        }

        $state = DB::table('grading_transport_state')
            ->where('id', 1)
            ->sharedLock()
            ->first();

        if ($state === null) {
            throw new LogicException('The grading transport state has not been initialized.');
        }

        $transport = (string) config('grading.transport', 'database');
        if ($transport !== $state->transport) {
            throw new LogicException('The configured grading transport does not match the persisted transport state.');
        }

        return [
            'transport' => (string) $state->transport,
            'generation' => (int) $state->generation,
        ];
    }

    /**
     * @return array{transport: string, generation: int}
     */
    public function current(): array
    {
        $state = DB::table('grading_transport_state')->where('id', 1)->first();
        if ($state === null) {
            throw new LogicException('The grading transport state has not been initialized.');
        }

        return [
            'transport' => (string) $state->transport,
            'generation' => (int) $state->generation,
        ];
    }

    public function matches(string $transport, int $generation): bool
    {
        $state = $this->current();

        return $state['transport'] === $transport && $state['generation'] === $generation;
    }
}
