import { HttpErrorResponse } from '@angular/common/http';
import { signal } from '@angular/core';
import { Observable } from 'rxjs';
import {
  StudentAnswerSaveInput,
  StudentAnswerSaveResult,
  StudentAnswerValue,
  StudentResourceResponse,
} from './student-assessment.types';

export type AnswerSaveStatus = 'saved' | 'unsaved' | 'saving' | 'failed' | 'conflict';

export interface AnswerConflict {
  local: StudentAnswerValue;
  server: {
    revision: number;
    selected_option_id: number | null;
    response_text: string | null;
  } | null;
}

export interface AnswerSaveFailure {
  message: string;
  canRetry: boolean;
}

type SaveRequest = StudentAnswerSaveInput;
type SaveOperation = (
  input: StudentAnswerSaveInput,
) => Observable<StudentResourceResponse<StudentAnswerSaveResult>>;

export class QuestionAnswerSaveQueue {
  readonly status = signal<AnswerSaveStatus>('saved');
  readonly revision = signal(0);
  readonly conflict = signal<AnswerConflict | null>(null);
  readonly failure = signal<AnswerSaveFailure | null>(null);

  private latestLocal: StudentAnswerValue;
  private serverValue: StudentAnswerValue;
  private pendingValue: StudentAnswerValue | null = null;
  private pendingReady = false;
  private inFlight = false;
  private failedRequest: SaveRequest | null = null;
  private debounceTimer: ReturnType<typeof setTimeout> | null = null;
  private readonly waiters: Array<(saved: boolean) => void> = [];

  constructor(
    initialRevision: number,
    initialValue: StudentAnswerValue,
    private readonly saveOperation: SaveOperation,
  ) {
    this.revision.set(initialRevision);
    this.latestLocal = this.copyValue(initialValue);
    this.serverValue = this.copyValue(initialValue);
  }

  get localValue(): StudentAnswerValue {
    return this.copyValue(this.latestLocal);
  }

  get hasUnsavedChanges(): boolean {
    return this.status() !== 'saved'
      || this.inFlight
      || this.pendingValue !== null
      || this.debounceTimer !== null;
  }

  enqueue(value: StudentAnswerValue, debounce: boolean): void {
    this.latestLocal = this.copyValue(value);

    if (
      this.status() === 'saved'
      && !this.inFlight
      && this.pendingValue === null
      && this.valuesEqual(value, this.serverValue)
    ) {
      return;
    }

    this.pendingValue = this.copyValue(value);
    this.pendingReady = !debounce;
    this.failedRequest = null;
    this.failure.set(null);
    this.status.set(
      this.conflict() !== null ? 'conflict' : this.inFlight ? 'saving' : 'unsaved',
    );
    this.clearTimer();

    if (debounce) {
      this.debounceTimer = setTimeout(() => {
        this.debounceTimer = null;
        this.pendingReady = true;
        this.drain();
      }, 400);
    } else {
      this.drain();
    }
  }

  flush(): Promise<boolean> {
    if (this.conflict() !== null || this.failedRequest !== null || this.failure() !== null) {
      return Promise.resolve(false);
    }

    this.clearTimer();
    if (this.pendingValue !== null) {
      this.pendingReady = true;
    }

    return new Promise((resolve) => {
      this.waiters.push(resolve);
      this.drain();
      this.resolveWaitersIfSettled();
    });
  }

  retry(): void {
    if (this.inFlight || this.conflict() !== null) {
      return;
    }

    this.failure.set(null);
    if (this.failedRequest !== null) {
      const request = this.failedRequest;
      this.failedRequest = null;
      this.send(request);
      return;
    }

    if (this.pendingValue !== null) {
      this.pendingReady = true;
      this.drain();
    }
  }

  resolveWithServer(): StudentAnswerValue | null {
    const conflict = this.conflict();
    if (conflict?.server === null || conflict === null) {
      return null;
    }

    const value = {
      selected_option_id: conflict.server.selected_option_id,
      response_text: conflict.server.response_text,
    };
    this.revision.set(conflict.server.revision);
    this.serverValue = this.copyValue(value);
    this.latestLocal = this.copyValue(value);
    this.pendingValue = null;
    this.failedRequest = null;
    this.conflict.set(null);
    this.failure.set(null);
    this.status.set('saved');

    return value;
  }

  keepLocalAndSave(): void {
    const conflict = this.conflict();
    if (conflict?.server === null || conflict === null || this.inFlight) {
      return;
    }

    this.revision.set(conflict.server.revision);
    this.conflict.set(null);
    this.failure.set(null);
    this.pendingValue = this.copyValue(this.latestLocal);
    this.pendingReady = true;
    this.status.set('unsaved');
    this.drain();
  }

  private drain(): void {
    if (
      this.inFlight
      || this.failedRequest !== null
      || this.conflict() !== null
      || this.pendingValue === null
      || !this.pendingReady
    ) {
      this.resolveWaitersIfSettled();
      return;
    }

    const value = this.pendingValue;
    this.pendingValue = null;
    this.pendingReady = false;
    this.send({
      revision: this.revision(),
      mutation_uuid: crypto.randomUUID(),
      ...value,
    });
  }

  private send(request: SaveRequest): void {
    this.inFlight = true;
    this.status.set('saving');

    this.saveOperation(request).subscribe({
      next: (response) => {
        this.inFlight = false;
        const saved = response.data;
        this.revision.set(saved.revision);
        this.serverValue = {
          selected_option_id: saved.selected_option_id,
          response_text: saved.response_text,
        };
        this.failedRequest = null;
        this.failure.set(null);

        if (this.pendingValue === null) {
          this.status.set('saved');
        } else {
          this.status.set('unsaved');
          this.drain();
        }

        this.resolveWaitersIfSettled();
      },
      error: (error: unknown) => {
        this.inFlight = false;

        if (error instanceof HttpErrorResponse && error.status === 409) {
          this.conflict.set({
            local: this.copyValue(this.latestLocal),
            server: this.readServerState(error.error?.current),
          });
          this.failure.set({
            message: error.error?.message
              ?? 'This answer changed elsewhere. Compare both responses before choosing one.',
            canRetry: false,
          });
          this.status.set('conflict');
          this.resolveWaiters(false);
          return;
        }

        this.failedRequest = request;
        this.failure.set({
          message: this.failureMessage(error),
          canRetry: this.isTransient(error),
        });
        this.status.set('failed');
        this.resolveWaiters(false);
      },
    });
  }

  private readServerState(value: unknown): AnswerConflict['server'] {
    if (value === null || typeof value !== 'object') {
      return null;
    }

    const current = value as Record<string, unknown>;
    if (
      typeof current['revision'] !== 'number'
      || (current['selected_option_id'] !== null
        && typeof current['selected_option_id'] !== 'number')
      || (current['response_text'] !== null
        && typeof current['response_text'] !== 'string')
    ) {
      return null;
    }

    return {
      revision: current['revision'],
      selected_option_id: current['selected_option_id'],
      response_text: current['response_text'],
    };
  }

  private isTransient(error: unknown): boolean {
    if (!(error instanceof HttpErrorResponse)) {
      return false;
    }

    return error.status === 0
      || error.status === 408
      || error.status === 429
      || error.status >= 500;
  }

  private failureMessage(error: unknown): string {
    if (error instanceof HttpErrorResponse && error.status === 422) {
      return 'The answer was rejected. Check the response and try again.';
    }

    if (error instanceof HttpErrorResponse && error.status === 401) {
      return 'Your session expired. Sign in again before continuing.';
    }

    if (error instanceof HttpErrorResponse && error.status === 403) {
      return 'You are not allowed to change this answer.';
    }

    return 'This answer has not been saved. Your latest response is still on this page.';
  }

  private valuesEqual(left: StudentAnswerValue, right: StudentAnswerValue): boolean {
    return left.selected_option_id === right.selected_option_id
      && left.response_text === right.response_text;
  }

  private copyValue(value: StudentAnswerValue): StudentAnswerValue {
    return {
      selected_option_id: value.selected_option_id,
      response_text: value.response_text,
    };
  }

  private clearTimer(): void {
    if (this.debounceTimer !== null) {
      clearTimeout(this.debounceTimer);
      this.debounceTimer = null;
    }
  }

  private resolveWaitersIfSettled(): void {
    if (this.inFlight || this.pendingValue !== null || this.debounceTimer !== null) {
      return;
    }

    if (this.failedRequest !== null || this.conflict() !== null) {
      this.resolveWaiters(false);
      return;
    }

    this.resolveWaiters(true);
  }

  private resolveWaiters(saved: boolean): void {
    while (this.waiters.length > 0) {
      this.waiters.shift()?.(saved);
    }
  }
}
