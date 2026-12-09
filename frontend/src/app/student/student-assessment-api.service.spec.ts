import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { StudentAssessmentApiService } from './student-assessment-api.service';

describe('StudentAssessmentApiService', () => {
  let api: StudentAssessmentApiService;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        StudentAssessmentApiService,
      ],
    });
    api = TestBed.inject(StudentAssessmentApiService);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    http.verify();
    vi.useRealTimers();
  });

  it('retries transient answer-save failures with bounded exponential delays', async () => {
    vi.useFakeTimers();
    let failed = false;
    api.saveAnswer(21, 31, {
      revision: 1,
      mutation_uuid: 'c1ff7f8a-0e69-4b13-8396-d54f069325fd',
      selected_option_id: 42,
      response_text: null,
    }).subscribe({ error: () => { failed = true; } });

    for (const delay of [250, 500, 1000]) {
      http.expectOne('/api/student/submissions/21/answers/31')
        .flush({ message: 'Temporary server error.' }, { status: 503, statusText: 'Unavailable' });
      await vi.advanceTimersByTimeAsync(delay);
    }

    http.expectOne('/api/student/submissions/21/answers/31')
      .flush({ message: 'Temporary server error.' }, { status: 503, statusText: 'Unavailable' });
    expect(failed).toBe(true);
    http.expectNone('/api/student/submissions/21/answers/31');
  });

  it('does not retry a permanent stale-answer conflict', () => {
    let failed = false;
    api.saveAnswer(21, 31, {
      revision: 1,
      mutation_uuid: 'c1ff7f8a-0e69-4b13-8396-d54f069325fd',
      selected_option_id: 42,
      response_text: null,
    }).subscribe({ error: () => { failed = true; } });

    http.expectOne('/api/student/submissions/21/answers/31')
      .flush({ code: 'stale_answer_revision' }, { status: 409, statusText: 'Conflict' });

    expect(failed).toBe(true);
    http.expectNone('/api/student/submissions/21/answers/31');
  });
});
