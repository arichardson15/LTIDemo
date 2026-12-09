import { HttpErrorResponse } from '@angular/common/http';
import { Subject } from 'rxjs';
import { QuestionAnswerSaveQueue } from './question-answer-save-queue';
import {
  StudentAnswerSaveInput,
  StudentAnswerSaveResult,
  StudentResourceResponse,
} from './student-assessment.types';

describe('QuestionAnswerSaveQueue', () => {
  afterEach(() => vi.useRealTimers());

  it('debounces free-text edits before sending an autosave', () => {
    vi.useFakeTimers();
    const requests: StudentAnswerSaveInput[] = [];
    const reply = new Subject<StudentResourceResponse<StudentAnswerSaveResult>>();
    const queue = new QuestionAnswerSaveQueue(0, emptyAnswer(), (input) => {
      requests.push(input);
      return reply;
    });

    queue.enqueue({ selected_option_id: null, response_text: 'draft response' }, true);
    vi.advanceTimersByTime(399);
    expect(requests).toHaveLength(0);

    vi.advanceTimersByTime(1);
    expect(requests).toHaveLength(1);
    expect(requests[0]?.response_text).toBe('draft response');
    reply.next(response(requests[0]!, 1));
    reply.complete();
  });

  it('coalesces edits for the same question and sends the latest value after the current save', () => {
    const requests: StudentAnswerSaveInput[] = [];
    const replies: Array<Subject<StudentResourceResponse<StudentAnswerSaveResult>>> = [];
    const queue = new QuestionAnswerSaveQueue(0, emptyAnswer(), (input) => {
      requests.push(input);
      const reply = new Subject<StudentResourceResponse<StudentAnswerSaveResult>>();
      replies.push(reply);
      return reply;
    });

    queue.enqueue({ selected_option_id: null, response_text: 'first' }, false);
    queue.enqueue({ selected_option_id: null, response_text: 'intermediate' }, false);
    queue.enqueue({ selected_option_id: null, response_text: 'latest' }, false);

    expect(requests).toHaveLength(1);
    expect(requests[0]?.response_text).toBe('first');

    replies[0]?.next(response(requests[0]!, 1));
    replies[0]?.complete();

    expect(requests).toHaveLength(2);
    expect(requests[1]?.response_text).toBe('latest');
    expect(requests[1]?.revision).toBe(1);

    replies[1]?.next(response(requests[1]!, 2));
    replies[1]?.complete();
    expect(queue.status()).toBe('saved');
    expect(queue.revision()).toBe(2);
  });

  it('retains the local response and requires an explicit choice after a stale conflict', () => {
    const replies: Array<Subject<StudentResourceResponse<StudentAnswerSaveResult>>> = [];
    const queue = new QuestionAnswerSaveQueue(2, emptyAnswer(), () => {
      const reply = new Subject<StudentResourceResponse<StudentAnswerSaveResult>>();
      replies.push(reply);
      return reply;
    });
    const local = { selected_option_id: null, response_text: 'my edit' };

    queue.enqueue(local, false);
    replies[0]?.error(new HttpErrorResponse({
      status: 409,
      error: {
        message: 'This answer changed elsewhere.',
        current: {
          question_id: 7,
          revision: 3,
          selected_option_id: null,
          response_text: 'server edit',
        },
      },
    }));

    expect(queue.status()).toBe('conflict');
    expect(queue.conflict()?.local).toEqual(local);
    expect(queue.conflict()?.server?.response_text).toBe('server edit');
    expect(queue.resolveWithServer()).toEqual({
      selected_option_id: null,
      response_text: 'server edit',
    });
    expect(queue.status()).toBe('saved');
  });

  it('retains and saves the newest edit after a transient failure', () => {
    const requests: StudentAnswerSaveInput[] = [];
    const replies: Array<Subject<StudentResourceResponse<StudentAnswerSaveResult>>> = [];
    const queue = new QuestionAnswerSaveQueue(0, emptyAnswer(), (input) => {
      requests.push(input);
      const reply = new Subject<StudentResourceResponse<StudentAnswerSaveResult>>();
      replies.push(reply);
      return reply;
    });

    queue.enqueue({ selected_option_id: null, response_text: 'first' }, false);
    replies[0]?.error(new HttpErrorResponse({ status: 503 }));
    queue.enqueue({ selected_option_id: null, response_text: 'latest' }, false);

    expect(requests).toHaveLength(2);
    expect(queue.localValue.response_text).toBe('latest');
    expect(queue.status()).toBe('saving');

    replies[1]?.next(response(requests[1]!, 1));
    replies[1]?.complete();
    expect(queue.status()).toBe('saved');
  });

  function emptyAnswer(): { selected_option_id: number | null; response_text: string | null } {
    return { selected_option_id: null, response_text: null };
  }

  function response(
    request: StudentAnswerSaveInput,
    revision: number,
  ): StudentResourceResponse<StudentAnswerSaveResult> {
    return {
      data: {
        question_id: 7,
        revision,
        selected_option_id: request.selected_option_id,
        response_text: request.response_text,
        mutation_uuid: request.mutation_uuid,
        replayed: false,
      },
    };
  }
});
