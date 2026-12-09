import { HttpClient, HttpParams } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { Observable } from 'rxjs';
import {
  Assessment,
  AssessmentContentInput,
  AssessmentListFilters,
  AssessmentPage,
  AssessmentResourceResponse,
  AssessmentVersion,
} from './assessment.types';

@Injectable({ providedIn: 'root' })
export class AssessmentApiService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/admin/assessments';

  list(filters: AssessmentListFilters): Observable<AssessmentPage<Assessment>> {
    let params = new HttpParams()
      .set('page', filters.page)
      .set('per_page', filters.perPage);

    if (filters.search.trim()) {
      params = params.set('search', filters.search.trim());
    }

    if (filters.status !== 'all') {
      params = params.set('status', filters.status);
    }

    return this.http.get<AssessmentPage<Assessment>>(this.baseUrl, { params });
  }

  create(content: AssessmentContentInput): Observable<AssessmentResourceResponse<Assessment>> {
    return this.http.post<AssessmentResourceResponse<Assessment>>(this.baseUrl, content);
  }

  get(assessmentId: number): Observable<AssessmentResourceResponse<Assessment>> {
    return this.http.get<AssessmentResourceResponse<Assessment>>(
      `${this.baseUrl}/${assessmentId}`,
    );
  }

  versions(
    assessmentId: number,
    page = 1,
  ): Observable<AssessmentPage<AssessmentVersion>> {
    return this.http.get<AssessmentPage<AssessmentVersion>>(
      `${this.baseUrl}/${assessmentId}/versions`,
      { params: new HttpParams().set('page', page).set('per_page', 50) },
    );
  }

  getVersion(
    assessmentId: number,
    versionId: number,
  ): Observable<AssessmentResourceResponse<AssessmentVersion>> {
    return this.http.get<AssessmentResourceResponse<AssessmentVersion>>(
      `${this.baseUrl}/${assessmentId}/versions/${versionId}`,
    );
  }

  createDraft(
    assessmentId: number,
  ): Observable<AssessmentResourceResponse<AssessmentVersion>> {
    return this.http.post<AssessmentResourceResponse<AssessmentVersion>>(
      `${this.baseUrl}/${assessmentId}/versions`,
      {},
    );
  }

  updateDraft(
    assessmentId: number,
    versionId: number,
    lockVersion: number,
    content: AssessmentContentInput,
  ): Observable<AssessmentResourceResponse<AssessmentVersion>> {
    return this.http.put<AssessmentResourceResponse<AssessmentVersion>>(
      `${this.baseUrl}/${assessmentId}/versions/${versionId}`,
      { ...content, lock_version: lockVersion },
    );
  }

  publish(
    assessmentId: number,
    versionId: number,
    lockVersion: number,
  ): Observable<AssessmentResourceResponse<AssessmentVersion>> {
    return this.http.post<AssessmentResourceResponse<AssessmentVersion>>(
      `${this.baseUrl}/${assessmentId}/versions/${versionId}/publish`,
      { lock_version: lockVersion },
    );
  }

  discard(
    assessmentId: number,
    versionId: number,
    lockVersion: number,
  ): Observable<AssessmentResourceResponse<AssessmentVersion>> {
    return this.http.post<AssessmentResourceResponse<AssessmentVersion>>(
      `${this.baseUrl}/${assessmentId}/versions/${versionId}/discard`,
      { lock_version: lockVersion },
    );
  }

  archive(assessmentId: number): Observable<AssessmentResourceResponse<Assessment>> {
    return this.http.post<AssessmentResourceResponse<Assessment>>(
      `${this.baseUrl}/${assessmentId}/archive`,
      {},
    );
  }
}
