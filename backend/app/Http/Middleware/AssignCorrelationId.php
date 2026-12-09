<?php

namespace App\Http\Middleware;

use App\Observability\EmfMetricEmitter;
use App\Support\CorrelationContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AssignCorrelationId
{
    public function __construct(
        private readonly EmfMetricEmitter $metrics,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);
        $supplied = $request->header('X-Correlation-ID');
        $correlationId = is_string($supplied) && preg_match(
            '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i',
            $supplied,
        ) === 1
            ? strtolower($supplied)
            : (string) Str::uuid();

        CorrelationContext::set($correlationId);

        try {
            $response = $next($request)->header('X-Correlation-ID', $correlationId);
            $statusClass = (string) intdiv($response->getStatusCode(), 100).'xx';
            $this->metrics->emit('api_request', [
                'Environment' => (string) env('APP_ENV', 'unknown'),
                'Service' => (string) env('OBSERVABILITY_SERVICE', 'api'),
                'RouteGroup' => $this->routeGroup($request),
                'StatusClass' => $statusClass,
            ], [
                'RequestCount' => ['unit' => 'Count', 'value' => 1],
                'RequestDuration' => [
                    'unit' => 'Milliseconds',
                    'value' => max(0, round((microtime(true) - $startedAt) * 1000, 3)),
                ],
                'ApiServerErrorCount' => [
                    'unit' => 'Count',
                    'value' => $response->getStatusCode() >= 500 ? 1 : 0,
                ],
            ]);

            return $response;
        } finally {
            CorrelationContext::clear();
        }
    }

    private function routeGroup(Request $request): string
    {
        if ($request->is('api/*')) {
            return str_starts_with($request->path(), 'api/admin/')
                ? 'api_admin'
                : (str_starts_with($request->path(), 'api/student/') ? 'api_student' : 'api');
        }

        return $request->is('up') ? 'health' : 'frontend';
    }
}
