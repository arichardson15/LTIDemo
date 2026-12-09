<?php

use App\Http\Controllers\Api\Admin\AssessmentController;
use App\Http\Controllers\Api\Admin\AssessmentVersionController;
use App\Http\Controllers\Api\Admin\ReportingController;
use App\Http\Controllers\Api\Student\AssessmentController as StudentAssessmentController;
use App\Http\Controllers\Api\Student\SubmissionController as StudentSubmissionController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\RoleDashboardController;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

Route::get('/health', function (): JsonResponse {
    return response()->json(['status' => 'ok']);
});

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:login');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);

    Route::prefix('admin')
        ->middleware('role:administrator')
        ->scopeBindings()
        ->group(function (): void {
            Route::get('/assessments', [AssessmentController::class, 'index']);
            Route::get('/reports/assessments', ReportingController::class)->middleware('throttle:reporting');
            Route::get('/reports/result-revisions', [ReportingController::class, 'resultRevisions'])
                ->middleware('throttle:reporting');
            Route::post('/assessments', [AssessmentController::class, 'store']);
            Route::get('/assessments/{assessment}', [AssessmentController::class, 'show']);
            Route::post('/assessments/{assessment}/archive', [AssessmentController::class, 'archive']);

            Route::get(
                '/assessments/{assessment}/versions',
                [AssessmentVersionController::class, 'index'],
            );
            Route::post(
                '/assessments/{assessment}/versions',
                [AssessmentVersionController::class, 'store'],
            );
            Route::get(
                '/assessments/{assessment}/versions/{version}',
                [AssessmentVersionController::class, 'show'],
            );
            Route::put(
                '/assessments/{assessment}/versions/{version}',
                [AssessmentVersionController::class, 'update'],
            );
            Route::post(
                '/assessments/{assessment}/versions/{version}/publish',
                [AssessmentVersionController::class, 'publish'],
            );
            Route::post(
                '/assessments/{assessment}/versions/{version}/discard',
                [AssessmentVersionController::class, 'discard'],
            );
        });

    Route::prefix('student')
        ->middleware('role:student')
        ->scopeBindings()
        ->group(function (): void {
            Route::get('/assessments', [StudentAssessmentController::class, 'index']);
            Route::get('/assessments/{assessment}', [StudentAssessmentController::class, 'show']);
            Route::post(
                '/assessments/{assessment}/submissions',
                [StudentAssessmentController::class, 'start'],
            );
            Route::get('/submissions', [StudentSubmissionController::class, 'index']);
            Route::get('/submissions/{submission}', [StudentSubmissionController::class, 'show']);
            Route::put(
                '/submissions/{submission}/answers/{question}',
                [StudentSubmissionController::class, 'saveAnswer'],
            );
            Route::post(
                '/submissions/{submission}/submit',
                [StudentSubmissionController::class, 'submit'],
            );
            Route::post(
                '/submissions/{submission}/cancel',
                [StudentSubmissionController::class, 'cancel'],
            );
        });

    Route::prefix('dashboards')->group(function (): void {
        Route::get('/administrator', RoleDashboardController::class)
            ->middleware('role:administrator');
        Route::get('/evaluator', RoleDashboardController::class)
            ->middleware('role:evaluator');
        Route::get('/student', RoleDashboardController::class)
            ->middleware('role:student');
    });
});
