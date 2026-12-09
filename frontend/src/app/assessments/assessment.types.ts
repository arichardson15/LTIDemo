export type AssessmentStatus = 'draft' | 'published' | 'archived';
export type AssessmentVersionStatus = 'draft' | 'published' | 'discarded';
export type AssessmentQuestionType = 'multiple_choice' | 'free_text';
export type AssessmentStatusFilter = 'all' | AssessmentStatus;

export interface AssessmentOption {
  id: number;
  option_text: string;
  position: number;
  is_correct: boolean;
}

export interface AssessmentQuestion {
  id: number;
  type: AssessmentQuestionType;
  prompt: string;
  grading_guide: string | null;
  points: number;
  position: number;
  is_required: boolean;
  options?: AssessmentOption[];
}

export interface AssessmentVersion {
  id: number;
  version_number: number;
  title: string;
  description: string | null;
  instructions: string | null;
  language_code: string;
  status: AssessmentVersionStatus;
  published_at: string | null;
  discarded_at: string | null;
  lock_version: number;
  questions_count?: number;
  questions?: AssessmentQuestion[];
  created_at: string;
  updated_at: string;
}

export interface Assessment {
  id: number;
  slug: string;
  status: AssessmentStatus;
  versions_count?: number;
  latest_published_version?: AssessmentVersion | null;
  active_draft_version?: AssessmentVersion | null;
  created_at: string;
  updated_at: string;
}

export interface AssessmentResourceResponse<T> {
  data: T;
}

export interface AssessmentPage<T> {
  data: T[];
  links: {
    first: string | null;
    last: string | null;
    prev: string | null;
    next: string | null;
  };
  meta: {
    current_page: number;
    from: number | null;
    last_page: number;
    per_page: number;
    to: number | null;
    total: number;
  };
}

export interface AssessmentOptionInput {
  option_text: string;
  position: number;
  is_correct: boolean;
}

export interface AssessmentQuestionInput {
  type: AssessmentQuestionType;
  prompt: string;
  grading_guide: string | null;
  points: number;
  position: number;
  is_required: boolean;
  options: AssessmentOptionInput[];
}

export interface AssessmentContentInput {
  title: string;
  description: string | null;
  instructions: string | null;
  language_code: string;
  questions: AssessmentQuestionInput[];
}

export interface AssessmentListFilters {
  search: string;
  status: AssessmentStatusFilter;
  page: number;
  perPage: number;
}
