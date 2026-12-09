import { Component, DestroyRef, inject, OnInit, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import { Subscription, retry, switchMap, throwError, timer } from 'rxjs';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { StudentAssessmentApiService } from './student-assessment-api.service';
import { StudentSubmission } from './student-assessment.types';

@Component({
  selector: 'app-student-submission-complete',
  imports: [DatePipe, RouterLink],
  template: `
    <main class="confirmation-page">
      <a routerLink="/student">← Student dashboard</a>
      @if (loading()) {
        <p role="status">Loading submission…</p>
      } @else if (error()) {
        <p class="error" role="alert">{{ error() }}</p>
      } @else if (submission(); as item) {
        <section class="confirmation-card">
          @if (item.status === 'submitted') {
            <div class="check" aria-hidden="true">✓</div>
            <p class="eyebrow">SUBMISSION RECEIVED</p>
            <h1>Assessment submitted</h1>
            <p>
              Your responses for <strong>{{ item.version.title }}</strong> have been received.
              Grading will begin automatically. You can leave this page and check back later.
            </p>
            <dl>
              <div><dt>Version</dt><dd>{{ item.version.version_number }}</dd></div>
              <div><dt>Attempt</dt><dd>{{ item.attempt_number }}</dd></div>
              <div><dt>Submitted</dt><dd>{{ item.submitted_at | date: 'medium' }}</dd></div>
            </dl>
          } @else if (item.status === 'grading') {
            <p class="eyebrow">GRADING</p>
            <h1>Your assessment is being graded</h1>
            <p>Your submitted responses are read-only while grading is in progress.</p>
          } @else if (item.status === 'awaiting_review') {
            <p class="eyebrow">AWAITING REVIEW</p>
            <h1>Your responses need evaluator review</h1>
            <p>Automated grading is complete. An evaluator must review the free-text responses.</p>
          } @else if (item.status === 'grading_failed') {
            <p class="eyebrow">GRADING DELAYED</p>
            <h1>We could not complete grading</h1>
            <p>Your submission is safe. Please check again later or contact support.</p>
          } @else if (item.status === 'graded') {
            <p class="eyebrow">RESULT AVAILABLE</p>
            <h1>Assessment graded</h1>
            @if (item.result; as result) {
              <dl>
                <div><dt>Score</dt><dd>{{ result.score }} / {{ result.max_score }}</dd></div>
                <div><dt>Demonstration level</dt><dd>{{ result.proficiency_level }}</dd></div>
                <div><dt>Graded</dt><dd>{{ result.graded_at | date: 'medium' }}</dd></div>
              </dl>
              <p class="disclaimer">{{ result.rubric_disclaimer }}</p>
            }
          } @else if (item.status === 'cancelled') {
            <p class="eyebrow">ATTEMPT CANCELLED</p>
            <h1>This attempt was cancelled</h1>
            <p>The cancelled attempt is read-only. You may start a new attempt from the assessment page.</p>
          } @else {
            <p class="eyebrow">ATTEMPT IN PROGRESS</p>
            <h1>This assessment is not submitted yet</h1>
            <p>Your saved progress is available. Continue the attempt to review and submit it.</p>
            <a class="primary-button" [routerLink]="['/student/submissions', item.id]">Resume assessment</a>
          }
          @if (item.status !== 'in_progress') {
            <a class="primary-button" routerLink="/student">Return to dashboard</a>
          }
          <button type="button" class="refresh-button" (click)="refresh()" [disabled]="loading()">
            {{ polling() ? 'Refresh now' : 'Refresh status' }}
          </button>
          @if (polling()) {
            <p role="status">Status refreshes automatically while grading is in progress.</p>
          }
          @if (refreshError()) {
            <p class="error" role="alert">{{ refreshError() }}</p>
          }
        </section>
      }
    </main>
  `,
  styles: [`
    :host { display: block; min-height: 100vh; color: #172437; }
    .confirmation-page { max-width: 46rem; margin: auto; padding: 2rem clamp(1rem, 4vw, 3rem); }
    .confirmation-page > a { color: #1d4ed8; font-weight: 650; text-decoration: none; }
    .confirmation-card { margin-top: 2rem; padding: clamp(1.5rem, 5vw, 3rem); border: 1px solid #e2e8f0; border-radius: .9rem; background: #fff; text-align: center; }
    .check { display: grid; width: 3.5rem; height: 3.5rem; margin: 0 auto 1rem; place-items: center; border-radius: 50%; background: #dcfce7; color: #15803d; font-size: 1.8rem; font-weight: 800; }
    .eyebrow { color: #2563eb; font-size: .72rem; font-weight: 750; letter-spacing: .13em; }
    h1 { margin: .4rem 0 1rem; color: #172554; font-size: clamp(2rem, 5vw, 2.8rem); letter-spacing: -.05em; }
    .confirmation-card > p:not(.eyebrow) { color: #64748b; line-height: 1.65; }
    dl { display: flex; justify-content: center; flex-wrap: wrap; gap: 1.5rem; margin: 2rem 0; }
    dl div { min-width: 7rem; }
    dt { color: #64748b; font-size: .8rem; }
    dd { margin: .3rem 0 0; color: #172554; font-weight: 700; }
    .primary-button { display: inline-block; border-radius: .5rem; padding: .8rem 1rem; background: #1d4ed8; color: #fff; font-weight: 700; text-decoration: none; }
    .error { color: #991b1b; }
    .disclaimer { margin-top: 1.5rem; color: #64748b; font-size: .85rem; }
    .refresh-button { margin: 1rem .5rem 0; border: 1px solid #cbd5e1; border-radius: .5rem; padding: .8rem 1rem; background: #fff; color: #1e293b; font-weight: 700; cursor: pointer; }
    .refresh-button:disabled { opacity: .6; cursor: wait; }
  `],
})
export class StudentSubmissionCompleteComponent implements OnInit {
  private readonly route = inject(ActivatedRoute);
  private readonly api = inject(StudentAssessmentApiService);
  private readonly destroyRef = inject(DestroyRef);
  private pollRequest: Subscription | null = null;
  private submissionId = 0;
  private transientFailures = 0;

  readonly submission = signal<StudentSubmission | null>(null);
  readonly loading = signal(true);
  readonly error = signal<string | null>(null);
  readonly polling = signal(false);
  readonly refreshError = signal<string | null>(null);

  ngOnInit(): void {
    this.submissionId = Number(this.route.snapshot.paramMap.get('submissionId'));
    if (!Number.isInteger(this.submissionId) || this.submissionId < 1) {
      this.error.set('This submission could not be found.');
      this.loading.set(false);
      return;
    }

    this.fetchStatus(0, true);
  }

  refresh(): void {
    this.transientFailures = 0;
    this.fetchStatus(0, false);
  }

  private fetchStatus(delayMs: number, initial: boolean): void {
    this.pollRequest?.unsubscribe();
    this.polling.set(delayMs > 0 || this.isProcessing(this.submission()?.status));
    this.refreshError.set(null);

    this.pollRequest = timer(delayMs).pipe(
      switchMap(() => this.api.submission(this.submissionId).pipe(
        retry({
          count: 2,
          delay: (error: unknown, retryCount: number) => this.isTransient(error)
            ? timer(500 * 2 ** (retryCount - 1))
            : throwError(() => error),
        }),
      )),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe({
      next: (response) => {
        this.submission.set(response.data);
        this.loading.set(false);
        this.transientFailures = 0;
        if (this.isProcessing(response.data.status)) {
          this.fetchStatus(5000, false);
        } else {
          this.polling.set(false);
        }
      },
      error: (error: unknown) => {
        this.loading.set(false);
        if (initial && this.submission() === null) {
          this.error.set('This submission could not be loaded.');
          this.polling.set(false);
          return;
        }

        if (this.isTransient(error) && this.transientFailures < 3) {
          this.transientFailures++;
          this.refreshError.set('Status could not be refreshed yet. Retrying automatically.');
          this.fetchStatus(Math.min(5000 * 2 ** (this.transientFailures - 1), 20000), false);
          return;
        }

        this.polling.set(false);
        this.refreshError.set(error instanceof HttpErrorResponse && [401, 403].includes(error.status)
          ? 'Your session cannot access this submission. Sign in again to refresh it.'
          : 'Automatic status refresh stopped. Use Refresh status to try again.');
      },
    });
  }

  private isProcessing(status: StudentSubmission['status'] | undefined): boolean {
    return status === 'submitted' || status === 'grading';
  }

  private isTransient(error: unknown): boolean {
    if (!(error instanceof HttpErrorResponse)) {
      return false;
    }

    return error.status === 0 || error.status === 408 || error.status === 429 || error.status >= 500;
  }
}
