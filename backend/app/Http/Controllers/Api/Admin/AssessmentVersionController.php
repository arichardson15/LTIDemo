<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CreateAssessmentVersionRequest;
use App\Http\Requests\Admin\DiscardAssessmentVersionRequest;
use App\Http\Requests\Admin\IndexAssessmentVersionsRequest;
use App\Http\Requests\Admin\PublishAssessmentVersionRequest;
use App\Http\Requests\Admin\UpdateAssessmentVersionRequest;
use App\Http\Resources\Admin\AssessmentVersionResource;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Services\AssessmentManagementService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\JsonResponse;

class AssessmentVersionController extends Controller
{
    public function index(
        Assessment $assessment,
        IndexAssessmentVersionsRequest $request,
    ): AnonymousResourceCollection {
        return AssessmentVersionResource::collection(
            $assessment->versions()
                ->withCount('questions')
                ->orderByDesc('version_number')
                ->paginate($request->validated('per_page') ?? 15)
                ->withQueryString(),
        );
    }

    public function store(
        Assessment $assessment,
        CreateAssessmentVersionRequest $request,
        AssessmentManagementService $service,
    ): JsonResponse {
        $version = $service->createDraftVersion($assessment, $request->user());

        return AssessmentVersionResource::make($version)->response()->setStatusCode(201);
    }

    public function show(Assessment $assessment, AssessmentVersion $version): AssessmentVersionResource
    {
        Gate::authorize('view', $assessment);
        Gate::authorize('view', $version);

        $version = $assessment->versions()
            ->whereKey($version->id)
            ->with(['questions.options'])
            ->firstOrFail();

        return AssessmentVersionResource::make($version);
    }

    public function update(
        Assessment $assessment,
        AssessmentVersion $version,
        UpdateAssessmentVersionRequest $request,
        AssessmentManagementService $service,
    ): AssessmentVersionResource {
        $version = $service->updateDraft(
            $assessment,
            $version->id,
            $request->validated('lock_version'),
            $request->safe()->except('lock_version'),
        );

        return AssessmentVersionResource::make($version);
    }

    public function publish(
        Assessment $assessment,
        AssessmentVersion $version,
        PublishAssessmentVersionRequest $request,
        AssessmentManagementService $service,
    ): AssessmentVersionResource {
        $version = $service->publishVersion(
            $assessment,
            $version->id,
            $request->validated('lock_version'),
        );

        return AssessmentVersionResource::make($version);
    }

    public function discard(
        Assessment $assessment,
        AssessmentVersion $version,
        DiscardAssessmentVersionRequest $request,
        AssessmentManagementService $service,
    ): AssessmentVersionResource {
        $version = $service->discardDraft(
            $assessment,
            $version->id,
            $request->validated('lock_version'),
        );

        return AssessmentVersionResource::make($version);
    }
}
