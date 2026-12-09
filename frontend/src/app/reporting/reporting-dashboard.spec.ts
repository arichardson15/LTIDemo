import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { Subject } from 'rxjs';
import { ReportingApiService, ReportingAssessmentResponse, ReportingRevisionResponse } from './reporting-api.service';
import { ReportingDashboardComponent } from './reporting-dashboard';

function summary(slug: string): ReportingAssessmentResponse {
  return {
    data: [{
      assessment_id: 1,
      assessment_slug: slug,
      assessment_status: 'published',
      assessment_version_id: 2,
      version_number: 1,
      version_title: 'Version one',
      language_code: 'en',
      started_attempts: 1,
      submitted_attempts: 1,
      cancelled_attempts: 0,
      awaiting_manual_review: 0,
      successfully_graded_attempts: 1,
      currently_failed_attempts: 0,
      failed_grading_attempts: 0,
      completion_rate_percent: '100.00',
      average_normalized_score_percent: '75.0000',
      average_grading_turnaround_seconds: '2.000000',
      proficiency_distribution: { B1: 1 },
    }],
    meta: {
      pagination: { page: 1, per_page: 100, total: 1, last_page: 1 },
      freshness: {
        state: 'current',
        last_successful_sync_at: null,
        pending_event_count: 0,
        failed_event_count: 0,
        oldest_unprocessed_event_age_seconds: null,
        expired_claim_count: 0,
        synchronization_lag_seconds: null,
        initial_backfill_complete: true,
      },
      cache: { status: 'miss', cached_at: null, age_seconds: null },
    },
  };
}

describe('ReportingDashboardComponent', () => {
  let fixture: ComponentFixture<ReportingDashboardComponent>;
  let summaryRequests: Subject<ReportingAssessmentResponse>[];
  let revisionRequests: Subject<ReportingRevisionResponse>[];

  beforeEach(async () => {
    summaryRequests = [];
    revisionRequests = [];
    const api = {
      assessments: () => {
        const request = new Subject<ReportingAssessmentResponse>();
        summaryRequests.push(request);
        return request.asObservable();
      },
      resultRevisions: () => {
        const request = new Subject<ReportingRevisionResponse>();
        revisionRequests.push(request);
        return request.asObservable();
      },
    };

    await TestBed.configureTestingModule({
      imports: [ReportingDashboardComponent],
      providers: [
        provideRouter([]),
        { provide: ReportingApiService, useValue: api },
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(ReportingDashboardComponent);
    fixture.detectChanges();
  });

  it('cancels outdated filter requests and does not render their late responses', async () => {
    await new Promise((resolve) => setTimeout(resolve, 125));
    const oldSummary = summaryRequests[0];
    const oldRevisions = revisionRequests[0];
    expect(oldSummary).toBeDefined();

    fixture.componentInstance.filters.assessmentId = '42';
    fixture.componentInstance.updateFilters();
    await new Promise((resolve) => setTimeout(resolve, 125));

    expect(oldSummary.observers).toHaveLength(0);
    expect(oldRevisions.observers).toHaveLength(0);
    oldSummary.next(summary('outdated'));
    summaryRequests[1].next(summary('current'));
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain('current');
    expect(fixture.nativeElement.textContent).not.toContain('outdated');
  });

  it('explains that incomplete backfill is distinct from an outstanding backlog', () => {
    const component = fixture.componentInstance;
    component.freshness.set({
      state: 'delayed',
      last_successful_sync_at: null,
      pending_event_count: 0,
      failed_event_count: 0,
      oldest_unprocessed_event_age_seconds: null,
      expired_claim_count: 0,
      synchronization_lag_seconds: null,
      initial_backfill_complete: false,
    });

    expect(component.freshnessLabel()).toBe(
      'No outstanding event backlog; initial backfill is incomplete',
    );
  });
});
