import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter, Router } from '@angular/router';
import { StudentAttemptComponent } from './student-attempt';

describe('StudentAttemptComponent', () => {
  let fixture: ComponentFixture<StudentAttemptComponent>;
  let http: HttpTestingController;

  beforeEach(async () => {
    await TestBed.configureTestingModule({
      imports: [StudentAttemptComponent],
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

    fixture = TestBed.createComponent(StudentAttemptComponent);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
  });

  afterEach(() => {
    http.verify();
    vi.restoreAllMocks();
  });

  it('restores saved progress, autosaves a choice, and submits only after saves finish', async () => {
    http.expectOne('/api/student/submissions/21').flush(submission());
    fixture.detectChanges();

    const component = fixture.componentInstance;
    expect(component.answeredCount()).toBe(1);
    expect(component.isOptionSelected(31, 42)).toBe(true);

    component.setChoice(component.questions[0]!, 41);
    const answerSave = http.expectOne('/api/student/submissions/21/answers/31');
    expect(answerSave.request.method).toBe('PUT');
    expect(answerSave.request.body.revision).toBe(1);
    expect(answerSave.request.body.selected_option_id).toBe(41);
    answerSave.flush({
      data: {
        question_id: 31,
        revision: 2,
        selected_option_id: 41,
        response_text: null,
        mutation_uuid: answerSave.request.body.mutation_uuid,
        replayed: false,
      },
    });

    vi.spyOn(window, 'confirm').mockReturnValue(true);
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    component.submitAttempt();
    await new Promise((resolve) => setTimeout(resolve, 0));

    const submit = http.expectOne('/api/student/submissions/21/submit');
    expect(submit.request.method).toBe('POST');
    submit.flush({ data: { ...submission().data, status: 'submitted' } });

    expect(TestBed.inject(Router).navigate).toHaveBeenCalledWith([
      '/student/submissions',
      21,
      'complete',
    ]);
  });

  it('preserves local and server values when an autosave conflicts', () => {
    http.expectOne('/api/student/submissions/21').flush(submission());
    const component = fixture.componentInstance;
    component.setChoice(component.questions[0]!, 41);

    http.expectOne('/api/student/submissions/21/answers/31').flush(
      {
        message: 'This answer changed elsewhere.',
        code: 'stale_answer_revision',
        current: {
          question_id: 31,
          revision: 2,
          selected_option_id: 42,
          response_text: null,
        },
      },
      { status: 409, statusText: 'Conflict' },
    );

    const conflict = component.queueFor(31).conflict();
    expect(conflict?.local.selected_option_id).toBe(41);
    expect(conflict?.server?.selected_option_id).toBe(42);
  });

  it('saves an explicit clear while preserving the answer revision', () => {
    http.expectOne('/api/student/submissions/21').flush(submission());
    const component = fixture.componentInstance;
    component.clearAnswer(component.questions[0]!);

    const clear = http.expectOne('/api/student/submissions/21/answers/31');
    expect(clear.request.body).toMatchObject({
      revision: 1,
      selected_option_id: null,
      response_text: null,
    });
    clear.flush({
      data: {
        question_id: 31,
        revision: 2,
        selected_option_id: null,
        response_text: null,
        mutation_uuid: clear.request.body.mutation_uuid,
        replayed: false,
      },
    });

    expect(component.answeredCount()).toBe(0);
    expect(component.queueFor(31).revision()).toBe(2);
  });

  function submission() {
    return {
      data: {
        id: 21,
        assessment_id: 9,
        attempt_number: 1,
        status: 'in_progress',
        started_at: '2026-01-01T10:00:00Z',
        submitted_at: null,
        version: {
          id: 5,
          version_number: 1,
          title: 'Spanish basics',
          description: null,
          instructions: 'Choose the best answer.',
          language_code: 'es',
          questions: [
            {
              id: 31,
              type: 'multiple_choice',
              prompt: 'What does hola mean?',
              points: '1.00',
              position: 1,
              is_required: true,
              options: [
                { id: 41, option_text: 'Hello', position: 1 },
                { id: 42, option_text: 'Goodbye', position: 2 },
              ],
            },
          ],
        },
        answers: [
          {
            question_id: 31,
            selected_option_id: 42,
            response_text: null,
            revision: 1,
          },
        ],
        answer_revisions: [{ question_id: 31, revision: 1 }],
      },
    };
  }
});
