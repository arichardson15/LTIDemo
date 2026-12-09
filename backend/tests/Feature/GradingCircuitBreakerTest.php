<?php

namespace Tests\Feature;

use App\Services\GradingCircuitBreaker;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class GradingCircuitBreakerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'grading.circuit_breaker.failure_threshold' => 1,
            'grading.circuit_breaker.cooldown_seconds' => 30,
            'grading.circuit_breaker.probe_lease_seconds' => 10,
        ]);
        Cache::store('database')->forget('grading:external-circuit:v1');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::store('database')->forget('grading:external-circuit:v1');

        parent::tearDown();
    }

    public function test_prolonged_outage_reopens_after_each_failed_half_open_probe(): void
    {
        $breaker = app(GradingCircuitBreaker::class);
        $first = $breaker->acquirePermit();
        $this->assertSame('open', $breaker->recordAvailabilityFailure($first));

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $deferred = $breaker->acquirePermit();
            $this->assertFalse($deferred->allowed);
            Carbon::setTestNow(now()->addSeconds($deferred->retryAfterSeconds + 1));

            $probe = $breaker->acquirePermit();
            $this->assertTrue($probe->allowed);
            $this->assertSame('half_open', $probe->state);
            $this->assertSame('open', $breaker->recordAvailabilityFailure($probe));
            $this->assertSame('open', $breaker->snapshot()['state']);
        }
    }

    public function test_only_one_half_open_probe_is_allowed_and_stale_probe_response_is_ignored(): void
    {
        $breaker = app(GradingCircuitBreaker::class);
        $permit = $breaker->acquirePermit();
        $breaker->recordAvailabilityFailure($permit);
        Carbon::setTestNow(now()->addSeconds(31));

        $probe = $breaker->acquirePermit();
        $concurrentProbe = $breaker->acquirePermit();
        $this->assertTrue($probe->allowed);
        $this->assertFalse($concurrentProbe->allowed);
        $this->assertSame('closed', $breaker->recordSuccess($probe));
        $this->assertNull($breaker->recordAvailabilityFailure($probe));
        $this->assertSame('closed', $breaker->snapshot()['state']);
    }

    public function test_terminated_probe_lease_expires_and_new_probe_recovers_the_breaker(): void
    {
        $breaker = app(GradingCircuitBreaker::class);
        $permit = $breaker->acquirePermit();
        $breaker->recordAvailabilityFailure($permit);
        Carbon::setTestNow(now()->addSeconds(31));

        $abandonedProbe = $breaker->acquirePermit();
        Carbon::setTestNow(now()->addSeconds(11));
        $replacementProbe = $breaker->acquirePermit();

        $this->assertGreaterThan($abandonedProbe->generation, $replacementProbe->generation);
        $this->assertNull($breaker->recordAvailabilityFailure($abandonedProbe));
        $this->assertSame('closed', $breaker->recordSuccess($replacementProbe));
        $this->assertSame('closed', $breaker->snapshot()['state']);
    }
}
