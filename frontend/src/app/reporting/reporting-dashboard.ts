import { KeyValuePipe } from '@angular/common';
import { Component, DestroyRef, OnInit, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { BehaviorSubject, catchError, debounceTime, distinctUntilChanged, map, of, switchMap, tap } from 'rxjs';
import {
  ReportingApiService,
  ReportingAssessment,
  ReportingAssessmentResponse,
  ReportingFilters,
  ReportingRevisionResponse,
} from './reporting-api.service';

type LoadState = 'loading' | 'loaded' | 'empty' | 'error';

const emptyFilters: ReportingFilters = {
  assessmentId: '',
  versionId: '',
  dateFrom: '',
  dateTo: '',
  page: 1,
};

function sameFilters(left: ReportingFilters, right: ReportingFilters): boolean {
  return left.assessmentId === right.assessmentId
    && left.versionId === right.versionId
    && left.dateFrom === right.dateFrom
    && left.dateTo === right.dateTo
    && left.page === right.page;
}

@Component({
  selector: 'app-reporting-dashboard',
  imports: [FormsModule, KeyValuePipe, RouterLink],
  templateUrl: './reporting-dashboard.html',
  styleUrl: './reporting-dashboard.scss',
})
export class ReportingDashboardComponent implements OnInit {
  private readonly api = inject(ReportingApiService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly filters$ = new BehaviorSubject<ReportingFilters>(emptyFilters);
  private readonly revisionPage$ = new BehaviorSubject(1);

  readonly filters = { ...emptyFilters };
  readonly assessmentState = signal<LoadState>('loading');
  readonly revisionState = signal<LoadState>('loading');
  readonly assessments = signal<ReportingAssessment[]>([]);
  readonly assessmentPagination = signal<ReportingAssessmentResponse['meta']['pagination'] | null>(null);
  readonly freshness = signal<ReportingAssessmentResponse['meta']['freshness'] | null>(null);
  readonly cacheInfo = signal<ReportingAssessmentResponse['meta']['cache'] | null>(null);
  readonly revisions = signal<ReportingRevisionResponse['data']>([]);
  readonly revisionPagination = signal<ReportingRevisionResponse['meta']['pagination'] | null>(null);
  readonly filterError = signal<string | null>(null);

  ngOnInit(): void {
    this.filters$
      .pipe(
        debounceTime(100),
        distinctUntilChanged(sameFilters),
        tap(() => {
          this.assessmentState.set('loading');
          this.filterError.set(null);
        }),
        switchMap((filters) =>
          this.api.assessments(filters).pipe(
            map((response) => ({ response, failed: false as const })),
            catchError(() => of({ response: null, failed: true as const })),
          ),
        ),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe(({ response, failed }) => {
        if (failed || response === null) {
          this.assessmentState.set('error');
          return;
        }
        this.assessments.set(response.data);
        this.assessmentPagination.set(response.meta.pagination);
        this.freshness.set(response.meta.freshness);
        this.cacheInfo.set(response.meta.cache);
        this.assessmentState.set(response.data.length === 0 ? 'empty' : 'loaded');
      });

    this.filters$
      .pipe(
        debounceTime(100),
        distinctUntilChanged(sameFilters),
        tap(() => this.revisionPage$.next(1)),
        switchMap((filters) =>
          this.revisionPage$.pipe(
            distinctUntilChanged(),
            tap(() => this.revisionState.set('loading')),
            switchMap((page) =>
              this.api.resultRevisions(filters, page).pipe(
                map((response) => ({ response, failed: false as const })),
                catchError(() => of({ response: null, failed: true as const })),
              ),
            ),
          ),
        ),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe(({ response, failed }) => {
        if (failed || response === null) {
          this.revisionState.set('error');
          return;
        }
        this.revisions.set(response.data);
        this.revisionPagination.set(response.meta.pagination);
        this.revisionState.set(response.data.length === 0 ? 'empty' : 'loaded');
      });
  }

  updateFilters(): void {
    this.filterError.set(null);
    if (this.filters.versionId && !this.filters.assessmentId) {
      this.filterError.set('Select an assessment before filtering by version.');
      return;
    }
    if (
      this.filters.dateFrom
      && this.filters.dateTo
      && this.filters.dateFrom > this.filters.dateTo
    ) {
      this.filterError.set('The start date must be on or before the end date (UTC).');
      return;
    }
    if (this.filters.dateFrom && this.filters.dateTo) {
      const days = (
        Date.parse(`${this.filters.dateTo}T00:00:00Z`)
        - Date.parse(`${this.filters.dateFrom}T00:00:00Z`)
      ) / 86_400_000;
      if (days >= 366) {
        this.filterError.set('Select a UTC date range no longer than 366 days.');
        return;
      }
    }
    this.filters$.next({ ...this.filters, page: 1 });
  }

  assessmentPage(delta: number): void {
    const pagination = this.assessmentPagination();
    if (!pagination) {
      return;
    }
    const page = pagination.page + delta;
    if (page >= 1 && page <= pagination.last_page) {
      this.filters$.next({ ...this.filters, page });
    }
  }

  revisionPage(delta: number): void {
    const pagination = this.revisionPagination();
    if (!pagination) {
      return;
    }
    const page = pagination.page + delta;
    if (page >= 1 && page <= pagination.last_page) {
      this.revisionPage$.next(page);
    }
  }

  attemptLabel(row: ReportingAssessment): string {
    return `${row.assessment_slug} · ${
      row.version_number === null ? 'unversioned' : `version ${row.version_number}`
    }`;
  }

  freshnessLabel(): string {
    const freshness = this.freshness();
    if (!freshness) {
      return 'Not available';
    }
    if (freshness.pending_event_count === 0 && freshness.failed_event_count === 0) {
      return freshness.initial_backfill_complete
        ? 'No outstanding event backlog'
        : 'No outstanding event backlog; initial backfill is incomplete';
    }
    return `${freshness.pending_event_count} pending, ${freshness.failed_event_count} failed`;
  }

  cacheLabel(): string {
    const cache = this.cacheInfo();
    if (!cache || cache.status === 'bypassed') {
      return 'Bypassed';
    }
    return cache.status === 'hit'
      ? `Cached response, ${cache.age_seconds ?? 0}s old`
      : 'Freshly computed';
  }

  proficiencyLabel(level: string): string {
    return `${level}: ${this.proficiencyDescription(level)}`;
  }

  distributionWidth(value: number, distribution: Record<string, number>): number {
    const maximum = Math.max(0, ...Object.values(distribution));

    return maximum === 0 ? 0 : (value / maximum) * 100;
  }

  private proficiencyDescription(level: string): string {
    const descriptions: Record<string, string> = {
      A1: 'beginner',
      A2: 'elementary',
      B1: 'intermediate',
      B2: 'upper intermediate',
      C1: 'advanced',
      C2: 'proficient',
    };

    return descriptions[level] ?? 'unclassified';
  }
}
