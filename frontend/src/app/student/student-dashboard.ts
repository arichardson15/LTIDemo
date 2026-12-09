import { HttpErrorResponse } from '@angular/common/http';
import { Component, DestroyRef, inject, OnInit, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { debounceTime, distinctUntilChanged, finalize, Subscription } from 'rxjs';
import { AuthService } from '../auth/auth.service';
import { StudentAssessmentApiService } from './student-assessment-api.service';
import {
  StudentAssessment,
  StudentPage,
  StudentSubmissionSummary,
} from './student-assessment.types';

@Component({
  selector: 'app-student-dashboard',
  imports: [DatePipe, ReactiveFormsModule, RouterLink],
  templateUrl: './student-dashboard.html',
  styleUrl: './student-dashboard.scss',
})
export class StudentDashboardComponent implements OnInit {
  private readonly api = inject(StudentAssessmentApiService);
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);
  private assessmentRequest?: Subscription;
  private submissionRequest?: Subscription;

  readonly currentUser = this.auth.currentUser;
  readonly search = new FormControl('', { nonNullable: true });
  readonly languageCode = new FormControl('', { nonNullable: true });
  readonly assessments = signal<StudentAssessment[]>([]);
  readonly assessmentLoading = signal(true);
  readonly assessmentError = signal<string | null>(null);
  readonly assessmentPage = signal(1);
  readonly assessmentLastPage = signal(1);
  readonly assessmentTotal = signal(0);

  readonly submissions = signal<StudentSubmissionSummary[]>([]);
  readonly submissionLoading = signal(true);
  readonly submissionError = signal<string | null>(null);
  readonly submissionPage = signal(1);
  readonly submissionLastPage = signal(1);
  readonly submissionTotal = signal(0);
  readonly signingOut = signal(false);
  readonly signOutError = signal<string | null>(null);

  ngOnInit(): void {
    this.search.valueChanges
      .pipe(debounceTime(250), distinctUntilChanged(), takeUntilDestroyed(this.destroyRef))
      .subscribe(() => {
        this.assessmentPage.set(1);
        this.loadAssessments();
      });

    this.languageCode.valueChanges
      .pipe(debounceTime(250), distinctUntilChanged(), takeUntilDestroyed(this.destroyRef))
      .subscribe(() => {
        this.assessmentPage.set(1);
        this.loadAssessments();
      });

    this.loadAssessments();
    this.loadSubmissions();
  }

  loadAssessments(): void {
    this.assessmentRequest?.unsubscribe();
    this.assessmentLoading.set(true);
    this.assessmentError.set(null);
    this.assessmentRequest = this.api
      .assessments({
        search: this.search.value,
        languageCode: this.languageCode.value,
        page: this.assessmentPage(),
        perPage: 10,
      })
      .pipe(finalize(() => this.assessmentLoading.set(false)))
      .subscribe({
        next: (page) => this.updateAssessmentPage(page),
        error: (error: unknown) => this.assessmentError.set(this.errorMessage(error)),
      });
  }

  loadSubmissions(page = this.submissionPage()): void {
    this.submissionRequest?.unsubscribe();
    this.submissionLoading.set(true);
    this.submissionError.set(null);
    this.submissionRequest = this.api
      .submissions(page)
      .pipe(finalize(() => this.submissionLoading.set(false)))
      .subscribe({
        next: (response) => {
          this.submissions.set(response.data);
          this.submissionPage.set(response.meta.current_page);
          this.submissionLastPage.set(response.meta.last_page);
          this.submissionTotal.set(response.meta.total);
        },
        error: (error: unknown) => this.submissionError.set(this.errorMessage(error)),
      });
  }

  changeAssessmentPage(offset: -1 | 1): void {
    const next = this.assessmentPage() + offset;
    if (next < 1 || next > this.assessmentLastPage()) {
      return;
    }

    this.assessmentPage.set(next);
    this.loadAssessments();
  }

  changeSubmissionPage(offset: -1 | 1): void {
    const next = this.submissionPage() + offset;
    if (next < 1 || next > this.submissionLastPage()) {
      return;
    }

    this.loadSubmissions(next);
  }

  signOut(): void {
    this.signOutError.set(null);
    this.signingOut.set(true);
    this.auth.logout()
      .pipe(finalize(() => this.signingOut.set(false)))
      .subscribe({
        next: () => void this.router.navigateByUrl('/login'),
        error: () => this.signOutError.set('Unable to sign out. Check your connection and try again.'),
      });
  }

  private updateAssessmentPage(page: StudentPage<StudentAssessment>): void {
    this.assessments.set(page.data);
    this.assessmentPage.set(page.meta.current_page);
    this.assessmentLastPage.set(page.meta.last_page);
    this.assessmentTotal.set(page.meta.total);
  }

  private errorMessage(error: unknown): string {
    if (error instanceof HttpErrorResponse && error.status === 401) {
      return 'Your session expired. Sign in again to continue.';
    }

    return 'The information could not be loaded. Check your connection and try again.';
  }
}
