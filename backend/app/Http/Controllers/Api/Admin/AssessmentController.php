<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ArchiveAssessmentRequest;
use App\Http\Requests\Admin\IndexAssessmentsRequest;
use App\Http\Requests\Admin\StoreAssessmentRequest;
use App\Http\Resources\Admin\AssessmentResource;
use App\Models\Assessment;
use App\Services\AssessmentManagementService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\JsonResponse;

class AssessmentController extends Controller
{
    public function index(IndexAssessmentsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $query = Assessment::query()
            ->with(['latestPublishedVersion', 'activeDraftVersion'])
            ->withCount('versions');

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(function ($assessments) use ($search): void {
                $assessments->where('slug', 'like', $search)
                    ->orWhereHas('versions', function ($versions) use ($search): void {
                        $versions->whereNull('discarded_at')
                            ->where('title', 'like', $search);
                    });
            });
        }

        return AssessmentResource::collection(
            $query->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->paginate($filters['per_page'] ?? 15)
                ->withQueryString(),
        );
    }

    public function store(
        StoreAssessmentRequest $request,
        AssessmentManagementService $service,
    ): JsonResponse {
        $assessment = $service->createAssessment(
            $request->user(),
            $request->validated(),
        );

        return AssessmentResource::make(
            $assessment->load(['latestPublishedVersion', 'activeDraftVersion.questions.options']),
        )->response()->setStatusCode(201);
    }

    public function show(Assessment $assessment): AssessmentResource
    {
        Gate::authorize('view', $assessment);

        return AssessmentResource::make(
            $assessment->load(['latestPublishedVersion', 'activeDraftVersion.questions.options'])
                ->loadCount('versions'),
        );
    }

    public function archive(
        ArchiveAssessmentRequest $request,
        Assessment $assessment,
        AssessmentManagementService $service,
    ): AssessmentResource {
        $assessment = $service->archiveAssessment($assessment);

        return AssessmentResource::make($assessment->loadCount('versions'));
    }
}
