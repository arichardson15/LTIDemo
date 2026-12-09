<?php

namespace App\Services;

use App\Enums\QuestionGradingStatus;
use App\Enums\QuestionType;
use App\Exceptions\PermanentGradingException;
use App\Models\Answer;
use App\Models\Question;
use App\Models\Submission;

class AutomatedGradingService
{
    /**
     * @return array{outcomes: list<array<string, int|string|bool|null>>, score: string, max_score: string, has_free_text: bool}
     */
    public function calculate(Submission $submission): array
    {
        $questions = $submission->assessmentVersion->questions->sortBy('position');
        $answers = $submission->answers->keyBy('question_id');
        $outcomes = [];
        $score = '0.00';
        $maxScore = '0.00';
        $hasFreeText = false;

        foreach ($questions as $question) {
            $maxScore = bcadd($maxScore, (string) $question->points, 2);
            if ($question->type === QuestionType::FreeText) {
                $hasFreeText = true;
                $outcomes[] = $this->pendingOutcome($question);

                continue;
            }

            $correctOption = $question->options->firstWhere('is_correct', true);
            if ($correctOption === null) {
                throw new PermanentGradingException('grading_data_invalid');
            }

            /** @var Answer|null $answer */
            $answer = $answers->get($question->id);
            $isCorrect = $answer?->selected_option_id !== null
                && (int) $answer->selected_option_id === (int) $correctOption->id;
            $questionScore = $isCorrect ? (string) $question->points : '0.00';
            $score = bcadd($score, $questionScore, 2);
            $outcomes[] = [
                'question_id' => (int) $question->id,
                'status' => QuestionGradingStatus::Automated->value,
                'score' => $questionScore,
                'max_score' => (string) $question->points,
                'is_correct' => $isCorrect,
            ];
        }

        if (bccomp($maxScore, '0.00', 2) <= 0) {
            throw new PermanentGradingException('grading_data_invalid');
        }

        return [
            'outcomes' => $outcomes,
            'score' => $score,
            'max_score' => $maxScore,
            'has_free_text' => $hasFreeText,
        ];
    }

    /**
     * @return array{question_id: int, status: string, score: null, max_score: string, is_correct: null}
     */
    private function pendingOutcome(Question $question): array
    {
        return [
            'question_id' => (int) $question->id,
            'status' => QuestionGradingStatus::PendingReview->value,
            'score' => null,
            'max_score' => (string) $question->points,
            'is_correct' => null,
        ];
    }
}
