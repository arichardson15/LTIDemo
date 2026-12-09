import { HttpClient, HttpErrorResponse, HttpParams } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { Observable, retry, throwError, timer } from 'rxjs';
import {
  StudentAnswerSaveInput,
  StudentAnswerSaveResult,
  StudentAssessment,
  StudentAssessmentFilters,
  StudentPage,
  StudentResourceResponse,
  StudentStartResponse,
  StudentSubmission,
  StudentSubmissionSummary,
} from './student-assessment.types';

@Injectable({ providedIn: 'root' })
export class StudentAssessmentApiService {
  private readonly http = inject(HttpClient);
  private readonly baseUrl = '/api/student';

  assessments(filters: StudentAssessmentFilters): Observable<StudentPage<StudentAssessment>> {
    let params = new HttpParams()
      .set('page', filters.page)
      .set('per_page', filters.perPage);

    if (filters.search.trim()) {
      params = params.set('search', filters.search.trim());
    }

    if (filters.languageCode.trim()) {
      params = params.set('language_code', filters.languageCode.trim());
    }

    return this.http.get<StudentPage<StudentAssessment>>(
      `${this.baseUrl}/assessments`,
      { params },
    );
  }

  assessment(id: number): Observable<StudentResourceResponse<StudentAssessment>> {
    return this.http.get<StudentResourceResponse<StudentAssessment>>(
      `${this.baseUrl}/assessments/${id}`,
    );
  }

  submissions(
    page = 1,
    assessmentId?: number,
  ): Observable<StudentPage<StudentSubmissionSummary>> {
    let params = new HttpParams().set('page', page).set('per_page', 50);
    if (assessmentId !== undefined) {
      params = params.set('assessment_id', assessmentId);
    }

    return this.http.get<StudentPage<StudentSubmissionSummary>>(
      `${this.baseUrl}/submissions`,
      { params },
    );
  }

  submission(id: number): Observable<StudentResourceResponse<StudentSubmission>> {
    return this.http.get<StudentResourceResponse<StudentSubmission>>(
      `${this.baseUrl}/submissions/${id}`,
    );
  }

  start(
    assessmentId: number,
    requestUuid: string,
  ): Observable<StudentStartResponse> {
    return this.withTransientRetries(
      this.http.post<StudentStartResponse>(
        `${this.baseUrl}/assessments/${assessmentId}/submissions`,
        { request_uuid: requestUuid },
      ),
    );
  }

  saveAnswer(
    submissionId: number,
    questionId: number,
    input: StudentAnswerSaveInput,
  ): Observable<StudentResourceResponse<StudentAnswerSaveResult>> {
    return this.withTransientRetries(
      this.http.put<StudentResourceResponse<StudentAnswerSaveResult>>(
        `${this.baseUrl}/submissions/${submissionId}/answers/${questionId}`,
        input,
      ),
    );
  }

  submit(id: number): Observable<StudentResourceResponse<StudentSubmission>> {
    return this.http.post<StudentResourceResponse<StudentSubmission>>(
      `${this.baseUrl}/submissions/${id}/submit`,
      {},
    );
  }

  cancel(id: number): Observable<StudentResourceResponse<StudentSubmission>> {
    return this.http.post<StudentResourceResponse<StudentSubmission>>(
      `${this.baseUrl}/submissions/${id}/cancel`,
      {},
    );
  }

  private withTransientRetries<T>(request: Observable<T>): Observable<T> {
    return request.pipe(
      retry({
        count: 3,
        delay: (error: unknown, retryCount: number) => {
          if (this.isTransient(error)) {
            return timer(250 * 2 ** (retryCount - 1));
          }

          return throwError(() => error);
        },
      }),
    );
  }

  private isTransient(error: unknown): boolean {
    if (!(error instanceof HttpErrorResponse)) {
      return false;
    }

    return error.status === 0
      || error.status === 408
      || error.status === 429
      || error.status >= 500;
  }
}
