<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Student\IndexSubmissionsRequest;
use App\Http\Requests\Student\SaveAnswerRequest;
use App\Http\Requests\Student\SubmissionActionRequest;
use App\Http\Resources\Student\StudentSubmissionResource;
use App\Http\Resources\Student\StudentSubmissionSummaryResource;
use App\Models\Submission;
use App\Services\StudentAssessmentService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\JsonResponse;

class SubmissionController extends Controller
{
    public function index(
        IndexSubmissionsRequest $request,
    ): AnonymousResourceCollection {
        $query = Submission::query()
            ->where('student_id', $request->user()->id)
            ->with(['assessmentVersion:id,assessment_id,version_number,title', 'latestResult']);

        if ($request->validated('assessment_id') !== null) {
            $query->where('assessment_id', $request->validated('assessment_id'));
        }

        return StudentSubmissionSummaryResource::collection(
            $query->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate($request->validated('per_page') ?? 15)
                ->withQueryString(),
        );
    }

    public function show(
        string $submission,
        IndexSubmissionsRequest $request,
        StudentAssessmentService $service,
    ): StudentSubmissionResource {
        $ownedSubmission = $service->findOwnedSubmission(
            (int) $submission,
            (int) $request->user()->id,
        );
        Gate::authorize('view', $ownedSubmission);

        return StudentSubmissionResource::make($ownedSubmission);
    }

    public function saveAnswer(
        string $submission,
        string $question,
        SaveAnswerRequest $request,
        StudentAssessmentService $service,
    ): JsonResponse {
        $ownedSubmission = $service->findOwnedSubmissionForAuthorization(
            (int) $submission,
            (int) $request->user()->id,
        );
        Gate::authorize('answer', $ownedSubmission);

        $answer = $service->saveAnswer(
            (int) $submission,
            (int) $request->user()->id,
            (int) $question,
            $request->validated(),
        );

        return response()->json(['data' => $answer]);
    }

    public function submit(
        string $submission,
        SubmissionActionRequest $request,
        StudentAssessmentService $service,
    ): StudentSubmissionResource {
        $ownedSubmission = $service->findOwnedSubmissionForAuthorization(
            (int) $submission,
            (int) $request->user()->id,
        );
        Gate::authorize('submit', $ownedSubmission);

        $ownedSubmission = $service->submit(
            $ownedSubmission->id,
            (int) $request->user()->id,
        );

        return StudentSubmissionResource::make($service->findOwnedSubmission(
            $ownedSubmission->id,
            (int) $request->user()->id,
        ));
    }

    public function cancel(
        string $submission,
        SubmissionActionRequest $request,
        StudentAssessmentService $service,
    ): StudentSubmissionResource {
        $ownedSubmission = $service->findOwnedSubmissionForAuthorization(
            (int) $submission,
            (int) $request->user()->id,
        );
        Gate::authorize('cancel', $ownedSubmission);

        $ownedSubmission = $service->cancel(
            $ownedSubmission->id,
            (int) $request->user()->id,
        );

        return StudentSubmissionResource::make($service->findOwnedSubmission(
            $ownedSubmission->id,
            (int) $request->user()->id,
        ));
    }
}
