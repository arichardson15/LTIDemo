import { HttpClient, HttpParams } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { Observable } from 'rxjs';

export interface ReportingFilters {
  assessmentId: string;
  versionId: string;
  dateFrom: string;
  dateTo: string;
  page: number;
}

export interface ReportingPagination {
  page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface ReportingFreshness {
  state: 'current' | 'delayed' | 'degraded' | 'unavailable';
  last_successful_sync_at: string | null;
  pending_event_count: number;
  failed_event_count: number;
  oldest_unprocessed_event_age_seconds: number | null;
  expired_claim_count: number;
  synchronization_lag_seconds: number | null;
  initial_backfill_complete: boolean;
}

export interface ReportingCacheInfo {
  status: 'hit' | 'miss' | 'bypassed';
  cached_at: string | null;
  age_seconds: number | null;
}

export interface ReportingAssessment {
  assessment_id: number;
  assessment_slug: string;
  assessment_status: string;
  assessment_version_id: number | null;
  version_number: number | null;
  version_title: string | null;
  language_code: string | null;
  started_attempts: number;
  submitted_attempts: number;
  cancelled_attempts: number;
  awaiting_manual_review: number;
  successfully_graded_attempts: number;
  currently_failed_attempts: number;
  failed_grading_attempts: number;
  completion_rate_percent: string | null;
  average_normalized_score_percent: string | null;
  average_grading_turnaround_seconds: string | null;
  proficiency_distribution: Record<string, number>;
}

export interface ReportingAssessmentResponse {
  data: ReportingAssessment[];
  meta: {
    pagination: ReportingPagination;
    freshness: ReportingFreshness;
    cache: ReportingCacheInfo;
  };
}

export interface ReportingResultRevision {
  result_id: number;
  submission_id: number;
  assessment_id: number;
  assessment_version_id: number;
  revision: number;
  score: string;
  max_score: string;
  normalized_percent: string;
  proficiency_level: string;
  grading_method: string;
  grading_version: string;
  algorithm_version: string | null;
  graded_at: string;
  is_latest: boolean;
}

export interface ReportingRevisionResponse {
  data: ReportingResultRevision[];
  meta: {
    pagination: ReportingPagination;
    cache: ReportingCacheInfo;
  };
}

@Injectable({ providedIn: 'root' })
export class ReportingApiService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/admin/reports';

  assessments(filters: ReportingFilters): Observable<ReportingAssessmentResponse> {
    let params = new HttpParams().set('page', filters.page).set('per_page', 100);
    params = this.addFilters(params, filters);

    return this.http.get<ReportingAssessmentResponse>(`${this.baseUrl}/assessments`, {
      params,
    });
  }

  resultRevisions(
    filters: ReportingFilters,
    page: number,
  ): Observable<ReportingRevisionResponse> {
    let params = new HttpParams().set('page', page).set('per_page', 10);
    params = this.addFilters(params, filters);

    return this.http.get<ReportingRevisionResponse>(
      `${this.baseUrl}/result-revisions`,
      { params },
    );
  }

  private addFilters(params: HttpParams, filters: ReportingFilters): HttpParams {
    if (filters.assessmentId) {
      params = params.set('assessment_id', filters.assessmentId);
    }
    if (filters.versionId) {
      params = params.set('version_id', filters.versionId);
    }
    if (filters.dateFrom) {
      params = params.set('date_from', filters.dateFrom);
    }
    if (filters.dateTo) {
      params = params.set('date_to', filters.dateTo);
    }

    return params;
  }
}
