import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, OnInit, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { finalize } from 'rxjs';
import { StudentAssessmentApiService } from './student-assessment-api.service';
import {
  StudentAssessment,
  StudentStartResponse,
  StudentSubmissionSummary,
} from './student-assessment.types';

@Component({
  selector: 'app-student-assessment-instructions',
  imports: [RouterLink],
  templateUrl: './student-assessment-instructions.html',
  styleUrl: './student-assessment-instructions.scss',
})
export class StudentAssessmentInstructionsComponent implements OnInit {
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly api = inject(StudentAssessmentApiService);

  readonly assessment = signal<StudentAssessment | null>(null);
  readonly attempts = signal<StudentSubmissionSummary[]>([]);
  readonly loading = signal(true);
  readonly starting = signal(false);
  readonly error = signal<string | null>(null);
  readonly historyError = signal<string | null>(null);

  ngOnInit(): void {
    const assessmentId = Number(this.route.snapshot.paramMap.get('assessmentId'));
    if (!Number.isInteger(assessmentId) || assessmentId < 1) {
      this.loading.set(false);
      this.error.set('This assessment could not be found.');
      return;
    }

    this.api.assessment(assessmentId).subscribe({
      next: (response) => this.assessment.set(response.data),
      error: (error: unknown) => {
        this.error.set(this.errorMessage(error, 'Assessment details could not be loaded.'));
        this.loading.set(false);
      },
      complete: () => this.loading.set(false),
    });

    this.api.submissions(1, assessmentId).subscribe({
      next: (response) => this.attempts.set(response.data),
      error: () => this.historyError.set('Your earlier attempts could not be loaded.'),
    });
  }

  startOrResume(): void {
    const assessment = this.assessment();
    if (assessment === null || this.starting()) {
      return;
    }

    this.error.set(null);
    this.starting.set(true);
    this.api
      .start(assessment.id, crypto.randomUUID())
      .pipe(finalize(() => this.starting.set(false)))
      .subscribe({
        next: (response: StudentStartResponse) => {
          void this.router.navigate(['/student/submissions', response.data.id]);
        },
        error: (error: unknown) => {
          this.error.set(this.errorMessage(
            error,
            'This assessment could not be started. It may have been archived.',
          ));
        },
      });
  }

  private errorMessage(error: unknown, fallback: string): string {
    if (error instanceof HttpErrorResponse && error.status === 401) {
      return 'Your session expired. Sign in again to continue.';
    }
    if (error instanceof HttpErrorResponse && error.status === 404) {
      return 'This assessment is no longer available.';
    }
    if (error instanceof HttpErrorResponse && error.status === 409) {
      return error.error?.message ?? 'This assessment is not accepting new attempts.';
    }

    return fallback;
  }
}
