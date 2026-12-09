export type StudentQuestionType = 'multiple_choice' | 'free_text';
export type StudentSubmissionStatus =
  | 'in_progress'
  | 'submitted'
  | 'grading'
  | 'awaiting_review'
  | 'graded'
  | 'grading_failed'
  | 'cancelled';

export interface StudentGradingResult {
  score: string;
  max_score: string;
  proficiency_level: 'A1' | 'A2' | 'B1' | 'B2' | 'C1' | 'C2';
  graded_at: string;
  rubric_disclaimer: string;
}

export interface StudentQuestionOption {
  id: number;
  option_text: string;
  position: number;
}

export interface StudentQuestion {
  id: number;
  type: StudentQuestionType;
  prompt: string;
  points: string;
  position: number;
  is_required: boolean;
  options: StudentQuestionOption[];
}

export interface StudentAssessment {
  id: number;
  slug: string;
  title: string;
  description: string | null;
  instructions: string | null;
  language_code: string;
  version_id: number;
  version_number: number;
  questions_count: number;
}

export interface StudentAnswerValue {
  selected_option_id: number | null;
  response_text: string | null;
}

export interface StudentSubmissionAnswer extends StudentAnswerValue {
  question_id: number;
  revision: number;
}

export interface StudentAnswerRevision {
  question_id: number;
  revision: number;
}

export interface StudentSubmission {
  id: number;
  assessment_id: number;
  attempt_number: number;
  status: StudentSubmissionStatus;
  started_at: string;
  submitted_at: string | null;
  result: StudentGradingResult | null;
  version: {
    id: number;
    version_number: number;
    title: string;
    description: string | null;
    instructions: string | null;
    language_code: string;
    questions: StudentQuestion[];
  };
  answers: StudentSubmissionAnswer[];
  answer_revisions: StudentAnswerRevision[];
}

export interface StudentSubmissionSummary {
  id: number;
  assessment_id: number;
  assessment_title: string;
  assessment_version_id: number;
  version_number: number;
  attempt_number: number;
  status: StudentSubmissionStatus;
  started_at: string;
  submitted_at: string | null;
  result: StudentGradingResult | null;
}

export interface StudentPage<T> {
  data: T[];
  links: {
    first: string | null;
    last: string | null;
    prev: string | null;
    next: string | null;
  };
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export interface StudentResourceResponse<T> {
  data: T;
}

export interface StudentStartResponse extends StudentResourceResponse<StudentSubmission> {
  resumed: boolean;
  replayed: boolean;
}

export interface StudentAssessmentFilters {
  search: string;
  languageCode: string;
  page: number;
  perPage: number;
}

export interface StudentAnswerSaveInput extends StudentAnswerValue {
  revision: number;
  mutation_uuid: string;
}

export interface StudentAnswerSaveResult extends StudentSubmissionAnswer {
  mutation_uuid: string;
  replayed: boolean;
}
