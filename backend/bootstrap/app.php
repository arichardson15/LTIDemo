<?php

use App\Exceptions\AssessmentConflictException;
use App\Exceptions\ReportingBusyException;
use App\Exceptions\ReportingUnavailableException;
use App\Exceptions\SubmissionConflictException;
use App\Http\Middleware\AssignCorrelationId;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\TrustAlbProxies;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignCorrelationId::class);
        $middleware->prepend(TrustAlbProxies::class);
        $middleware->statefulApi();
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (AssessmentConflictException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'code' => $exception->conflictCode,
                    'current_lock_version' => $exception->currentLockVersion,
                ], 409);
            }
        });
        $exceptions->render(function (SubmissionConflictException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'code' => $exception->conflictCode,
                    'current' => $exception->currentState,
                ], 409);
            }
        });
        $exceptions->render(function (ReportingUnavailableException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Reporting data is temporarily unavailable.',
                    'code' => 'reporting_unavailable',
                    'meta' => ['freshness' => ['state' => 'unavailable']],
                ], 503);
            }
        });
        $exceptions->render(function (ReportingBusyException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Reporting is busy. Please retry shortly.',
                    'code' => 'reporting_busy',
                ], 503);
            }
        });
        $exceptions->render(function (QueryException $exception, Request $request) {
            if ($request->is('api/*')) {
                report($exception);

                return response()->json([
                    'message' => 'An unexpected database error occurred.',
                ], 500);
            }
        });
    })->create();
