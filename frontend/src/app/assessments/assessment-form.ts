import { FormArray, FormControl, FormGroup, Validators } from '@angular/forms';
import {
  AssessmentQuestion,
  AssessmentQuestionType,
  AssessmentVersion,
} from './assessment.types';

export type OptionForm = FormGroup<{
  option_text: FormControl<string>;
  position: FormControl<number>;
  is_correct: FormControl<boolean>;
}>;

export type QuestionForm = FormGroup<{
  type: FormControl<AssessmentQuestionType>;
  prompt: FormControl<string>;
  grading_guide: FormControl<string>;
  points: FormControl<number>;
  position: FormControl<number>;
  is_required: FormControl<boolean>;
  options: FormArray<OptionForm>;
}>;

export type AssessmentForm = FormGroup<{
  title: FormControl<string>;
  description: FormControl<string>;
  instructions: FormControl<string>;
  language_code: FormControl<string>;
  questions: FormArray<QuestionForm>;
}>;

export function createOptionForm(
  option?: { option_text: string; position: number; is_correct: boolean },
): OptionForm {
  return new FormGroup({
    option_text: new FormControl(option?.option_text ?? '', { nonNullable: true }),
    position: new FormControl(option?.position ?? 1, {
      nonNullable: true,
      validators: [Validators.min(1), Validators.max(65535)],
    }),
    is_correct: new FormControl(option?.is_correct ?? false, { nonNullable: true }),
  });
}

export function createQuestionForm(question?: AssessmentQuestion): QuestionForm {
  const options = new FormArray<OptionForm>(
    (question?.options ?? []).map((option) => createOptionForm(option)),
  );

  return new FormGroup({
    type: new FormControl<AssessmentQuestionType>(
      question?.type ?? 'multiple_choice',
      { nonNullable: true },
    ),
    prompt: new FormControl(question?.prompt ?? '', { nonNullable: true }),
    grading_guide: new FormControl(question?.grading_guide ?? '', {
      nonNullable: true,
    }),
    points: new FormControl(question?.points ?? 1, {
      nonNullable: true,
      validators: [Validators.required, Validators.min(0.01), Validators.max(999999.99)],
    }),
    position: new FormControl(question?.position ?? 1, {
      nonNullable: true,
      validators: [Validators.min(1), Validators.max(65535)],
    }),
    is_required: new FormControl(question?.is_required ?? true, { nonNullable: true }),
    options,
  });
}

export function createAssessmentForm(version?: AssessmentVersion): AssessmentForm {
  return new FormGroup({
    title: new FormControl(version?.title ?? '', {
      nonNullable: true,
      validators: [Validators.required, Validators.maxLength(255)],
    }),
    description: new FormControl(version?.description ?? '', { nonNullable: true }),
    instructions: new FormControl(version?.instructions ?? '', { nonNullable: true }),
    language_code: new FormControl(version?.language_code ?? 'en', {
      nonNullable: true,
      validators: [Validators.required, Validators.maxLength(63)],
    }),
    questions: new FormArray<QuestionForm>(
      (version?.questions ?? []).map((question) => createQuestionForm(question)),
    ),
  });
}
