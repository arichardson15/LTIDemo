<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\IndexAssessmentsRequest;
use App\Http\Requests\Student\StartAssessmentRequest;
use App\Http\Resources\Student\StudentAssessmentResource;
use App\Http\Resources\Student\StudentSubmissionResource;
use App\Models\Assessment;
use App\Services\StudentAssessmentService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\JsonResponse;

class AssessmentController extends Controller
{
    public function index(
        IndexAssessmentsRequest $request,
        StudentAssessmentService $service,
    ): AnonymousResourceCollection {
        return StudentAssessmentResource::collection(
            $service->discover($request->validated()),
        );
    }

    public function show(
        Assessment $assessment,
        StudentAssessmentService $service,
    ): StudentAssessmentResource {
        $availableAssessment = $service->findAvailableAssessment($assessment->id);
        Gate::authorize('viewForStudent', $availableAssessment);

        return StudentAssessmentResource::make($availableAssessment);
    }

    public function start(
        Assessment $assessment,
        StartAssessmentRequest $request,
        StudentAssessmentService $service,
    ): JsonResponse {
        $result = $service->startOrResume(
            $assessment,
            $request->user(),
            $request->validated('request_uuid'),
        );

        return StudentSubmissionResource::make($result['submission'])
            ->additional([
                'resumed' => $result['resumed'],
                'replayed' => $result['replayed'],
            ])
            ->response()
            ->setStatusCode($result['resumed'] || $result['replayed'] ? 200 : 201);
    }
}
