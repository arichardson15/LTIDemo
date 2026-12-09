import { HttpErrorResponse } from '@angular/common/http';
import { Component, computed, inject, OnInit, signal } from '@angular/core';
import { ReactiveFormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { finalize, forkJoin } from 'rxjs';
import {
  AssessmentForm,
  createAssessmentForm,
  createOptionForm,
  createQuestionForm,
} from './assessment-form';
import { AssessmentApiService } from './assessment-api.service';
import { QuestionEditorComponent } from './question-editor';
import {
  Assessment,
  AssessmentContentInput,
  AssessmentQuestionInput,
  AssessmentVersion,
} from './assessment.types';

type ConfirmationAction = 'publish' | 'discard' | 'reload';

@Component({
  selector: 'app-assessment-editor',
  imports: [ReactiveFormsModule, RouterLink, QuestionEditorComponent],
  templateUrl: './assessment-editor.html',
  styleUrl: './assessment-editor.scss',
})
export class AssessmentEditorComponent implements OnInit {
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly api = inject(AssessmentApiService);

  readonly form: AssessmentForm = createAssessmentForm();
  readonly questions = this.form.controls.questions;
  readonly assessmentId = signal<number | null>(null);
  readonly version = signal<AssessmentVersion | null>(null);
  readonly assessment = signal<Assessment | null>(null);
  readonly loading = signal(true);
  readonly saving = signal(false);
  readonly publishing = signal(false);
  readonly discarding = signal(false);
  readonly error = signal<string | null>(null);
  readonly validationErrors = signal<string[]>([]);
  readonly conflict = signal(false);
  readonly confirmation = signal<ConfirmationAction | null>(null);
  readonly isReadOnly = computed(() => {
    const currentVersion = this.version();
    return currentVersion !== null && currentVersion.status !== 'draft';
  });
  readonly isCreateMode = computed(() => this.assessmentId() === null);

  ngOnInit(): void {
    const assessmentId = this.route.snapshot.paramMap.get('assessmentId');
    const versionId = this.route.snapshot.paramMap.get('versionId');

    if (assessmentId === null) {
      this.loading.set(false);
      return;
    }

    const parsedAssessmentId = Number(assessmentId);
    const parsedVersionId = Number(versionId);
    if (!Number.isSafeInteger(parsedAssessmentId) || !Number.isSafeInteger(parsedVersionId)) {
      this.loading.set(false);
      this.error.set('The assessment version could not be found.');
      return;
    }

    this.assessmentId.set(parsedAssessmentId);
    this.loadVersion(parsedVersionId);
  }

  saveDraft(): void {
    if (this.saving() || this.isReadOnly()) {
      return;
    }

    this.error.set(null);
    this.validationErrors.set([]);
    this.conflict.set(false);

    if (this.form.invalid) {
      this.form.markAllAsTouched();
      this.error.set('Review the highlighted fields before saving.');
      return;
    }

    const content = this.toPayload();
    const assessmentId = this.assessmentId();
    const currentVersion = this.version();
    this.saving.set(true);

    if (assessmentId === null) {
      this.api
        .create(content)
        .pipe(finalize(() => this.saving.set(false)))
        .subscribe({
          next: (response) => this.handleCreatedAssessment(response.data),
          error: (error: unknown) => this.handleRequestError(error),
        });
      return;
    }

    if (currentVersion === null) {
      this.saving.set(false);
      this.error.set('The draft is unavailable. Reload the assessment and try again.');
      return;
    }

    this.api
      .updateDraft(assessmentId, currentVersion.id, currentVersion.lock_version, content)
      .pipe(finalize(() => this.saving.set(false)))
      .subscribe({
        next: (response) => this.handleUpdatedVersion(response.data),
        error: (error: unknown) => this.handleRequestError(error),
      });
  }

  addQuestion(): void {
    const question = createQuestionForm();
    question.controls.options.push(createOptionForm());
    question.controls.options.push(
      createOptionForm({ option_text: '', position: 2, is_correct: false }),
    );
    this.questions.push(question);
    this.syncQuestionPositions();
    this.form.markAsDirty();
  }

  removeQuestion(index: number): void {
    this.questions.removeAt(index);
    this.syncQuestionPositions();
    this.form.markAsDirty();
  }

  moveQuestion(event: { index: number; offset: -1 | 1 }): void {
    const targetIndex = event.index + event.offset;
    if (targetIndex < 0 || targetIndex >= this.questions.length) {
      return;
    }

    const question = this.questions.at(event.index);
    this.questions.removeAt(event.index, { emitEvent: false });
    this.questions.insert(targetIndex, question, { emitEvent: false });
    this.syncQuestionPositions();
    this.form.markAsDirty();
  }

  beginPublish(): void {
    if (this.form.dirty) {
      this.error.set('Save your draft changes before publishing.');
      return;
    }

    this.confirmation.set('publish');
  }

  beginDiscard(): void {
    this.confirmation.set('discard');
  }

  beginReload(): void {
    this.confirmation.set('reload');
  }

  confirmAction(): void {
    const action = this.confirmation();
    this.confirmation.set(null);

    if (action === 'publish') {
      this.publishDraft();
    } else if (action === 'discard') {
      this.discardDraft();
    } else if (action === 'reload') {
      const versionId = this.route.snapshot.paramMap.get('versionId');
      if (versionId !== null) {
        this.loadVersion(Number(versionId));
      }
    }
  }

  cancelConfirmation(): void {
    this.confirmation.set(null);
  }

  createDraftFromPublished(): void {
    const assessmentId = this.assessmentId();
    if (
      assessmentId === null ||
      this.version()?.status !== 'published' ||
      this.assessment()?.status !== 'published' ||
      this.assessment()?.active_draft_version ||
      this.saving()
    ) {
      return;
    }

    this.saving.set(true);
    this.error.set(null);
    this.api
      .createDraft(assessmentId)
      .pipe(finalize(() => this.saving.set(false)))
      .subscribe({
        next: (response) => {
          void this.router.navigate([
            '/administrator/assessments',
            assessmentId,
            'versions',
            response.data.id,
          ]);
        },
        error: (error: unknown) => this.handleRequestError(error),
      });
  }

  returnToHistory(): void {
    const assessmentId = this.assessmentId();
    void this.router.navigate(
      assessmentId === null
        ? ['/administrator/assessments']
        : ['/administrator/assessments', assessmentId],
    );
  }

  private handleCreatedAssessment(assessment: Assessment): void {
    const createdVersion = assessment.active_draft_version;
    if (!createdVersion) {
      this.error.set('The assessment was created, but its draft version was not returned.');
      return;
    }

    void this.router.navigate([
      '/administrator/assessments',
      assessment.id,
      'versions',
      createdVersion.id,
    ]);
  }

  private handleUpdatedVersion(version: AssessmentVersion): void {
    this.version.set(version);
    this.populateForm(version);
    this.error.set(null);
    this.validationErrors.set([]);
  }

  private loadVersion(versionId: number): void {
    const assessmentId = this.assessmentId();
    if (assessmentId === null) {
      return;
    }

    this.loading.set(true);
    this.error.set(null);
    forkJoin({
      assessment: this.api.get(assessmentId),
      version: this.api.getVersion(assessmentId, versionId),
    })
      .pipe(finalize(() => this.loading.set(false)))
      .subscribe({
        next: (response) => {
          this.assessment.set(response.assessment.data);
          this.version.set(response.version.data);
          this.populateForm(response.version.data);
          this.conflict.set(false);
        },
        error: (error: unknown) => this.handleRequestError(error),
      });
  }

  private populateForm(version: AssessmentVersion): void {
    const replacement = createAssessmentForm(version);
    this.form.patchValue({
      title: replacement.controls.title.value,
      description: replacement.controls.description.value,
      instructions: replacement.controls.instructions.value,
      language_code: replacement.controls.language_code.value,
    });
    this.questions.clear();
    replacement.controls.questions.controls.forEach((question) => {
      this.questions.push(question);
    });

    if (this.isReadOnly()) {
      this.form.disable({ emitEvent: false });
    } else {
      this.form.enable({ emitEvent: false });
    }

    this.form.markAsPristine();
    this.form.markAsUntouched();
  }

  private publishDraft(): void {
    const assessmentId = this.assessmentId();
    const currentVersion = this.version();
    if (assessmentId === null || currentVersion === null || this.publishing()) {
      return;
    }

    this.publishing.set(true);
    this.error.set(null);
    this.api
      .publish(assessmentId, currentVersion.id, currentVersion.lock_version)
      .pipe(finalize(() => this.publishing.set(false)))
      .subscribe({
        next: (response) => {
          this.version.set(response.data);
          this.populateForm(response.data);
        },
        error: (error: unknown) => this.handleRequestError(error),
      });
  }

  private discardDraft(): void {
    const assessmentId = this.assessmentId();
    const currentVersion = this.version();
    if (assessmentId === null || currentVersion === null || this.discarding()) {
      return;
    }

    this.discarding.set(true);
    this.error.set(null);
    this.api
      .discard(assessmentId, currentVersion.id, currentVersion.lock_version)
      .pipe(finalize(() => this.discarding.set(false)))
      .subscribe({
        next: () => this.returnToHistory(),
        error: (error: unknown) => this.handleRequestError(error),
      });
  }

  private toPayload(): AssessmentContentInput {
    const value = this.form.getRawValue();
    const questions: AssessmentQuestionInput[] = value.questions.map((question, index) => ({
      type: question.type,
      prompt: question.prompt,
      grading_guide: question.grading_guide.trim() || null,
      points: question.points,
      position: index + 1,
      is_required: question.is_required,
      options: question.options.map((option, optionIndex) => ({
        option_text: option.option_text,
        position: optionIndex + 1,
        is_correct: option.is_correct,
      })),
    }));

    return {
      title: value.title,
      description: value.description.trim() || null,
      instructions: value.instructions.trim() || null,
      language_code: value.language_code.trim(),
      questions,
    };
  }

  private syncQuestionPositions(): void {
    this.questions.controls.forEach((question, index) => {
      question.controls.position.setValue(index + 1);
    });
  }

  private handleRequestError(error: unknown): void {
    if (error instanceof HttpErrorResponse && error.status === 409) {
      this.conflict.set(error.error?.code === 'stale_version');
      this.error.set(
        this.conflict()
          ? 'This draft changed after you opened it. Your unsaved edits are still here; reload only if you want to replace them with the latest saved content.'
          : (error.error?.message ?? 'The assessment changed and this action could not be completed.'),
      );
      return;
    }

    if (error instanceof HttpErrorResponse && error.status === 422) {
      const errors: unknown = error.error?.errors;
      this.validationErrors.set(
        errors !== null && typeof errors === 'object'
          ? Object.values(errors)
              .flatMap((messages) => Array.isArray(messages) ? messages : [])
              .filter((message): message is string => typeof message === 'string')
          : [],
      );
      this.error.set('The server found issues with this assessment. Review the messages and try again.');
      return;
    }

    if (error instanceof HttpErrorResponse && error.status === 401) {
      this.error.set('Your session has expired. Sign in again to continue.');
      return;
    }

    this.error.set('The assessment could not be saved. Check your connection and try again.');
  }
}
