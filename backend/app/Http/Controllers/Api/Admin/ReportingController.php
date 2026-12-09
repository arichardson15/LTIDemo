<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\ReportingAssessmentResource;
use App\Http\Resources\Admin\ReportingFreshnessResource;
use App\Http\Resources\Admin\ReportingResultRevisionResource;
use App\Services\ReportingReadService;
use App\Services\ReportingRevisionReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ReportingController extends Controller
{
    public function __invoke(Request $request, ReportingReadService $reporting): JsonResponse
    {
        $filters = $this->validatedFilters($request);
        $summary = $reporting->assessmentSummary(
            $filters['page'],
            $filters['per_page'],
            $filters['assessment_id'],
            $filters['version_id'],
            $filters['date_from'],
            $filters['date_to'],
        );

        return response()->json([
            'data' => ReportingAssessmentResource::collection(collect($summary['assessments']))->resolve(),
            'meta' => [
                'pagination' => $summary['pagination'],
                'freshness' => (new ReportingFreshnessResource($summary['freshness']))->resolve(),
                'cache' => $summary['cache'],
            ],
        ]);
    }

    public function resultRevisions(
        Request $request,
        ReportingRevisionReadService $reporting,
    ): JsonResponse {
        $filters = $this->validatedFilters($request, 10);
        $summary = $reporting->resultRevisions($filters);

        return response()->json([
            'data' => ReportingResultRevisionResource::collection(collect($summary['revisions']))->resolve(),
            'meta' => [
                'pagination' => $summary['pagination'],
                'cache' => $summary['cache'],
            ],
        ]);
    }

    /**
     * @return array{page: int, per_page: int, assessment_id: ?int, version_id: ?int, date_from: ?string, date_to: ?string}
     */
    private function validatedFilters(Request $request, int $defaultPerPage = 50): array
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'assessment_id' => ['sometimes', 'integer', 'min:1'],
            'version_id' => ['sometimes', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'required_with:date_to', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'required_with:date_from', 'date_format:Y-m-d'],
        ]);
        if (isset($filters['version_id']) && ! isset($filters['assessment_id'])) {
            abort(422, 'An assessment_id is required when filtering by version_id.');
        }

        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;
        if ($dateFrom !== null && $dateTo !== null) {
            $from = Carbon::createFromFormat('!Y-m-d', $dateFrom, 'UTC');
            $to = Carbon::createFromFormat('!Y-m-d', $dateTo, 'UTC');
            $maximumDays = max(1, (int) config('reporting.cache.date_range_limit_days', 366));
            if ($from->gt($to) || $from->diffInDays($to) >= $maximumDays) {
                abort(422, 'The UTC date range must be ordered and no longer than '.$maximumDays.' days.');
            }
        }

        return [
            'page' => (int) ($filters['page'] ?? 1),
            'per_page' => (int) ($filters['per_page'] ?? $defaultPerPage),
            'assessment_id' => isset($filters['assessment_id']) ? (int) $filters['assessment_id'] : null,
            'version_id' => isset($filters['version_id']) ? (int) $filters['version_id'] : null,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ];
    }
}
