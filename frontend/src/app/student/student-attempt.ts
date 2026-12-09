import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe } from '@angular/common';
import { Component, HostListener, inject, OnDestroy, OnInit, signal } from '@angular/core';
import { FormControl, FormGroup, ReactiveFormsModule } from '@angular/forms';
import { ActivatedRoute, CanDeactivateFn, Router, RouterLink } from '@angular/router';
import { Subscription } from 'rxjs';
import { finalize } from 'rxjs';
import { StudentAssessmentApiService } from './student-assessment-api.service';
import {
  StudentAnswerValue,
  StudentQuestion,
  StudentSubmission,
} from './student-assessment.types';
import { QuestionAnswerSaveQueue } from './question-answer-save-queue';

type AnswerForm = FormGroup<{
  selected_option_id: FormControl<number | null>;
  response_text: FormControl<string | null>;
}>;

@Component({
  selector: 'app-student-attempt',
  imports: [DatePipe, ReactiveFormsModule, RouterLink],
  templateUrl: './student-attempt.html',
  styleUrl: './student-attempt.scss',
})
export class StudentAttemptComponent implements OnInit, OnDestroy {
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly api = inject(StudentAssessmentApiService);
  private readonly forms = new Map<number, AnswerForm>();
  private readonly queues = new Map<number, QuestionAnswerSaveQueue>();
  private answerSubscriptions = new Subscription();

  readonly submission = signal<StudentSubmission | null>(null);
  readonly loading = signal(true);
  readonly loadError = signal<string | null>(null);
  readonly actionError = signal<string | null>(null);
  readonly reviewMode = signal(false);
  readonly actionPending = signal(false);
  readonly answeredCount = signal(0);
  readonly activeQuestionId = signal<number | null>(null);

  get questions(): StudentQuestion[] {
    return this.submission()?.version.questions ?? [];
  }

  get isTerminal(): boolean {
    return this.submission()?.status !== 'in_progress';
  }

  ngOnInit(): void {
    const submissionId = Number(this.route.snapshot.paramMap.get('submissionId'));
    if (!Number.isInteger(submissionId) || submissionId < 1) {
      this.loading.set(false);
      this.loadError.set('This attempt could not be found.');
      return;
    }

    this.loadSubmission(submissionId);
  }

  ngOnDestroy(): void {
    this.answerSubscriptions.unsubscribe();
  }

  formFor(questionId: number): AnswerForm {
    const form = this.forms.get(questionId);
    if (form === undefined) {
      throw new Error(`Answer form for question ${questionId} is not initialized.`);
    }

    return form;
  }

  queueFor(questionId: number): QuestionAnswerSaveQueue {
    const queue = this.queues.get(questionId);
    if (queue === undefined) {
      throw new Error(`Save queue for question ${questionId} is not initialized.`);
    }

    return queue;
  }

  canEdit(): boolean {
    return !this.isTerminal
      && !this.reviewMode()
      && !this.actionPending();
  }

  setChoice(question: StudentQuestion, optionId: number): void {
    if (!this.canEdit()) {
      return;
    }

    this.formFor(question.id).setValue({
      selected_option_id: optionId,
      response_text: null,
    });
  }

  clearAnswer(question: StudentQuestion): void {
    if (!this.canEdit()) {
      return;
    }

    this.formFor(question.id).setValue({
      selected_option_id: null,
      response_text: null,
    });
  }

  hasResponse(question: StudentQuestion): boolean {
    const value = this.formFor(question.id).getRawValue();
    return value.selected_option_id !== null || (value.response_text ?? '') !== '';
  }

  isOptionSelected(questionId: number, optionId: number): boolean {
    return this.formFor(questionId).controls.selected_option_id.value === optionId;
  }

  selectedOptionText(question: StudentQuestion): string {
    const selectedId = this.formFor(question.id).controls.selected_option_id.value;
    return question.options.find((option) => option.id === selectedId)?.option_text ?? 'No response';
  }

  displayAnswer(value: StudentAnswerValue, question: StudentQuestion): string {
    if (question.type === 'multiple_choice') {
      return question.options.find((option) => option.id === value.selected_option_id)?.option_text
        ?? 'No response';
    }

    return value.response_text || 'No response';
  }

  isAnswered(question: StudentQuestion): boolean {
    const value = this.formFor(question.id).getRawValue();
    return question.type === 'multiple_choice'
      ? value.selected_option_id !== null
      : (value.response_text ?? '').trim().length > 0;
  }

  requiredQuestionsRemaining(): StudentQuestion[] {
    return this.questions.filter((question) => question.is_required && !this.isAnswered(question));
  }

  jumpTo(questionId: number): void {
    this.reviewMode.set(false);
    this.actionPending.set(false);
    this.actionError.set(null);
    this.activeQuestionId.set(questionId);
    this.answeredCount.set(this.questions.filter((question) => this.isAnswered(question)).length);
    document.getElementById(`question-${questionId}`)?.scrollIntoView({
      behavior: 'smooth',
      block: 'center',
    });
  }

  openReview(): void {
    this.actionError.set(null);
    this.reviewMode.set(true);
  }

  editAnswers(): void {
    this.actionError.set(null);
    this.reviewMode.set(false);
  }

  retryAnswer(questionId: number): void {
    this.queueFor(questionId).retry();
  }

  useServerAnswer(question: StudentQuestion): void {
    const value = this.queueFor(question.id).resolveWithServer();
    if (value !== null) {
      this.formFor(question.id).setValue(value, { emitEvent: false });
      this.updateProgress();
    } else {
      this.reloadSubmission();
    }
  }

  saveLocalAnswer(questionId: number): void {
    this.queueFor(questionId).keepLocalAndSave();
  }

  submitAttempt(): void {
    if (this.actionPending() || this.isTerminal) {
      return;
    }

    if (this.requiredQuestionsRemaining().length > 0) {
      this.reviewMode.set(true);
      this.actionError.set('Answer every required question before submitting.');
      return;
    }

    if (!window.confirm('Submit this assessment? Your answers will become read-only.')) {
      return;
    }

    this.actionError.set(null);
    this.actionPending.set(true);
    void this.flushAll().then((saved) => {
      if (!saved) {
        this.actionPending.set(false);
        this.actionError.set(
          'Some answers are not saved yet. Resolve the save errors or conflicts before submitting.',
        );
        return;
      }

      const current = this.submission();
      if (current === null) {
        this.actionPending.set(false);
        return;
      }

      this.api.submit(current.id)
        .pipe(finalize(() => this.actionPending.set(false)))
        .subscribe({
          next: () => void this.router.navigate(['/student/submissions', current.id, 'complete']),
          error: (error: unknown) => this.actionError.set(this.errorMessage(
            error,
            'The assessment could not be submitted. Your attempt remains available.',
          )),
        });
    });
  }

  cancelAttempt(): void {
    const current = this.submission();
    if (current === null || this.actionPending() || this.isTerminal) {
      return;
    }

    if (!window.confirm('Cancel this attempt? You will not be able to change its answers afterward.')) {
      return;
    }

    this.actionPending.set(true);
    this.actionError.set(null);
    void this.flushAll().then((saved) => {
      if (!saved) {
        this.actionPending.set(false);
        this.actionError.set(
          'Resolve the unsaved answers before cancelling, or retry the failed saves and try again.',
        );
        return;
      }

      this.api.cancel(current.id)
        .pipe(finalize(() => this.actionPending.set(false)))
        .subscribe({
          next: () => void this.router.navigateByUrl('/student'),
          error: (error: unknown) => this.actionError.set(this.errorMessage(
            error,
            'The attempt could not be cancelled. It remains available to resume.',
          )),
        });
    });
  }

  reloadSubmission(): void {
    const current = this.submission();
    if (current === null || this.actionPending()) {
      return;
    }

    if (!window.confirm('Reload the latest saved answers? This will replace answers currently on this page.')) {
      return;
    }

    this.loadSubmission(current.id);
  }

  canDeactivate(): boolean {
    if (!this.hasUnsavedAnswers()) {
      return true;
    }

    return window.confirm(
      'Some answers may not have been saved. Leave this page anyway? Unsaved answers are not stored in your browser.',
    );
  }

  @HostListener('window:beforeunload', ['$event'])
  warnBeforeUnload(event: BeforeUnloadEvent): string | void {
    if (!this.hasUnsavedAnswers()) {
      return;
    }

    event.preventDefault();
    event.returnValue = '';
    return '';
  }

  private loadSubmission(submissionId: number): void {
    this.loading.set(true);
    this.loadError.set(null);
    this.api.submission(submissionId)
      .pipe(finalize(() => this.loading.set(false)))
      .subscribe({
        next: (response) => this.initializeSubmission(response.data),
        error: (error: unknown) => this.loadError.set(this.errorMessage(
          error,
          'This attempt could not be loaded.',
        )),
      });
  }

  private initializeSubmission(submission: StudentSubmission): void {
    this.submission.set(submission);
    this.reviewMode.set(submission.status !== 'in_progress');
    this.actionError.set(null);
    this.activeQuestionId.set(submission.version.questions[0]?.id ?? null);
    this.answerSubscriptions.unsubscribe();
    this.answerSubscriptions = new Subscription();
    this.forms.clear();
    this.queues.clear();

    const savedAnswers = new Map(
      submission.answers.map((answer) => [answer.question_id, answer]),
    );
    const revisions = new Map(
      submission.answer_revisions.map((revision) => [revision.question_id, revision.revision]),
    );

    for (const question of submission.version.questions) {
      const answer = savedAnswers.get(question.id);
      const initial: StudentAnswerValue = {
        selected_option_id: answer?.selected_option_id ?? null,
        response_text: answer?.response_text ?? null,
      };
      const form = new FormGroup({
        selected_option_id: new FormControl<number | null>(initial.selected_option_id),
        response_text: new FormControl<string | null>(initial.response_text),
      });
      const queue = new QuestionAnswerSaveQueue(
        revisions.get(question.id) ?? answer?.revision ?? 0,
        initial,
        (input) => this.api.saveAnswer(submission.id, question.id, input),
      );

      this.forms.set(question.id, form);
      this.queues.set(question.id, queue);
      this.answerSubscriptions.add(
        form.valueChanges.subscribe((value) => {
          const nextValue: StudentAnswerValue = question.type === 'multiple_choice'
            ? {
                selected_option_id: value.selected_option_id ?? null,
                response_text: null,
              }
            : {
                selected_option_id: null,
                response_text: value.response_text === '' ? null : value.response_text ?? null,
              };

          queue.enqueue(nextValue, question.type === 'free_text');
          this.updateProgress();
        }),
      );
    }

    this.answeredCount.set(submission.version.questions.filter((question) => {
      const answer = savedAnswers.get(question.id);
      return question.type === 'multiple_choice'
        ? answer?.selected_option_id != null
        : (answer?.response_text ?? '').trim().length > 0;
    }).length);
  }

  private updateProgress(): void {
    this.answeredCount.set(this.questions.filter((question) => this.isAnswered(question)).length);
  }

  private hasUnsavedAnswers(): boolean {
    return Array.from(this.queues.values()).some((queue) => queue.hasUnsavedChanges);
  }

  private flushAll(): Promise<boolean> {
    return Promise.all(Array.from(this.queues.values(), (queue) => queue.flush()))
      .then((results) => results.every(Boolean));
  }

  private errorMessage(error: unknown, fallback: string): string {
    if (error instanceof HttpErrorResponse && error.status === 401) {
      return 'Your session expired. Sign in again before continuing.';
    }
    if (error instanceof HttpErrorResponse && error.status === 404) {
      return 'This attempt could not be found.';
    }
    if (error instanceof HttpErrorResponse && error.status === 409) {
      return error.error?.message ?? 'The attempt changed elsewhere. Reload before continuing.';
    }

    return fallback;
  }
}

export const pendingStudentAnswerGuard: CanDeactivateFn<StudentAttemptComponent> =
  (component) => component.canDeactivate();
