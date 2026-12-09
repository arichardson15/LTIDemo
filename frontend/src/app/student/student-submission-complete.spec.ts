import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { StudentSubmissionCompleteComponent } from './student-submission-complete';

describe('StudentSubmissionCompleteComponent', () => {
  let fixture: ComponentFixture<StudentSubmissionCompleteComponent>;
  let http: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [StudentSubmissionCompleteComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        {
          provide: ActivatedRoute,
          useValue: {
            snapshot: {
              paramMap: convertToParamMap({ submissionId: '21' }),
            },
          },
        },
      ],
    }).compileComponents();
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    fixture?.destroy();
    http.verify();
    vi.useRealTimers();
  });

  it('polls processing states and stops at awaiting review with manual refresh available', async () => {
    vi.useFakeTimers();
    fixture = TestBed.createComponent(StudentSubmissionCompleteComponent);
    fixture.detectChanges();
    await vi.advanceTimersByTimeAsync(0);

    http.expectOne('/api/student/submissions/21')
      .flush({ data: submission('submitted') });
    await vi.advanceTimersByTimeAsync(5000);
    http.expectOne('/api/student/submissions/21')
      .flush({ data: submission('grading') });
    await vi.advanceTimersByTimeAsync(5000);
    http.expectOne('/api/student/submissions/21')
      .flush({ data: submission('awaiting_review') });

    await vi.advanceTimersByTimeAsync(15000);
    http.expectNone('/api/student/submissions/21');
    expect(fixture.nativeElement.textContent).toContain('need evaluator review');

    fixture.nativeElement.querySelector('button.refresh-button').click();
    await vi.advanceTimersByTimeAsync(0);
    http.expectOne('/api/student/submissions/21')
      .flush({ data: submission('awaiting_review') });
  });

  it('shows completed result scores and the demonstration rubric disclaimer', async () => {
    vi.useFakeTimers();
    fixture = TestBed.createComponent(StudentSubmissionCompleteComponent);
    fixture.detectChanges();
    await vi.advanceTimersByTimeAsync(0);
    http.expectOne('/api/student/submissions/21').flush({
      data: {
        ...submission('graded'),
        result: {
          score: '8.00',
          max_score: '10.00',
          proficiency_level: 'B1',
          graded_at: '2026-01-01T10:00:00Z',
          rubric_disclaimer: 'Illustrative demonstration labels; not validated.',
        },
      },
    });
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain('8.00 / 10.00');
    expect(fixture.nativeElement.textContent).toContain('B1');
    expect(fixture.nativeElement.textContent).toContain('not validated');
    await vi.advanceTimersByTimeAsync(10000);
    http.expectNone('/api/student/submissions/21');
  });

  it('does not retry authorization failures', async () => {
    vi.useFakeTimers();
    fixture = TestBed.createComponent(StudentSubmissionCompleteComponent);
    fixture.detectChanges();
    await vi.advanceTimersByTimeAsync(0);
    http.expectOne('/api/student/submissions/21')
      .flush({}, { status: 403, statusText: 'Forbidden' });

    await vi.advanceTimersByTimeAsync(20000);
    http.expectNone('/api/student/submissions/21');
  });

  it('retries transient polling failures with bounded backoff', async () => {
    vi.useFakeTimers();
    fixture = TestBed.createComponent(StudentSubmissionCompleteComponent);
    fixture.detectChanges();
    await vi.advanceTimersByTimeAsync(0);

    http.expectOne('/api/student/submissions/21')
      .flush({}, { status: 503, statusText: 'Unavailable' });
    await vi.advanceTimersByTimeAsync(500);
    http.expectOne('/api/student/submissions/21')
      .flush({}, { status: 503, statusText: 'Unavailable' });
    await vi.advanceTimersByTimeAsync(1000);
    http.expectOne('/api/student/submissions/21')
      .flush({ data: submission('grading') });

    await vi.advanceTimersByTimeAsync(5000);
    http.expectOne('/api/student/submissions/21')
      .flush({ data: submission('graded') });
    await vi.advanceTimersByTimeAsync(10000);
    http.expectNone('/api/student/submissions/21');
  });

  function submission(status: string) {
    return {
      id: 21,
      assessment_id: 9,
      attempt_number: 1,
      status,
      started_at: '2026-01-01T09:00:00Z',
      submitted_at: '2026-01-01T10:00:00Z',
      result: null,
      version: {
        id: 5,
        version_number: 1,
        title: 'Spanish basics',
        description: null,
        instructions: null,
        language_code: 'es',
        questions: [],
      },
      answers: [],
      answer_revisions: [],
    };
  }
});
