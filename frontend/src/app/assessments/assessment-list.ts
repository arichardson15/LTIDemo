import { HttpErrorResponse } from '@angular/common/http';
import { Component, DestroyRef, inject, OnInit, signal } from '@angular/core';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { debounceTime, distinctUntilChanged, finalize } from 'rxjs';
import { AssessmentApiService } from './assessment-api.service';
import {
  Assessment,
  AssessmentPage,
  AssessmentStatus,
  AssessmentStatusFilter,
} from './assessment.types';

@Component({
  selector: 'app-assessment-list',
  imports: [ReactiveFormsModule, RouterLink],
  templateUrl: './assessment-list.html',
  styleUrl: './assessment-list.scss',
})
export class AssessmentListComponent implements OnInit {
  private readonly api = inject(AssessmentApiService);
  private readonly destroyRef = inject(DestroyRef);

  readonly search = new FormControl('', { nonNullable: true });
  readonly assessments = signal<Assessment[]>([]);
  readonly status = signal<AssessmentStatusFilter>('all');
  readonly loading = signal(true);
  readonly error = signal<string | null>(null);
  readonly page = signal(1);
  readonly lastPage = signal(1);
  readonly total = signal(0);

  ngOnInit(): void {
    this.search.valueChanges
      .pipe(
        debounceTime(250),
        distinctUntilChanged(),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe(() => {
        this.page.set(1);
        this.load();
      });

    this.load();
  }

  load(): void {
    this.loading.set(true);
    this.error.set(null);

    this.api
      .list({
        search: this.search.value,
        status: this.status(),
        page: this.page(),
        perPage: 10,
      })
      .pipe(finalize(() => this.loading.set(false)))
      .subscribe({
        next: (response: AssessmentPage<Assessment>) => {
          this.assessments.set(response.data);
          this.page.set(response.meta.current_page);
          this.lastPage.set(response.meta.last_page);
          this.total.set(response.meta.total);
        },
        error: (error: unknown) => {
          this.error.set(this.errorMessage(error));
        },
      });
  }

  setStatus(event: Event): void {
    if (!(event.target instanceof HTMLSelectElement)) {
      return;
    }

    const value = event.target.value;
    if (value === 'all' || this.isAssessmentStatus(value)) {
      this.status.set(value);
      this.page.set(1);
      this.load();
    }
  }

  changePage(offset: -1 | 1): void {
    const nextPage = this.page() + offset;
    if (nextPage < 1 || nextPage > this.lastPage()) {
      return;
    }

    this.page.set(nextPage);
    this.load();
  }

  displayTitle(assessment: Assessment): string {
    return (
      assessment.active_draft_version?.title ??
      assessment.latest_published_version?.title ??
      'Untitled draft'
    );
  }

  private isAssessmentStatus(value: string): value is AssessmentStatus {
    return value === 'draft' || value === 'published' || value === 'archived';
  }

  private errorMessage(error: unknown): string {
    if (error instanceof HttpErrorResponse && error.status === 401) {
      return 'Your session has expired. Sign in again to manage assessments.';
    }

    return 'Assessments could not be loaded. Check your connection and try again.';
  }
}
