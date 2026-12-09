using System.Globalization;
using LTIDemo.Grading.Api.Contracts;

namespace LTIDemo.Grading.Api.Application;

public sealed class MultipleChoiceGradingEngine(GradeRequestValidator validator) : IGradingEngine
{
    public GradeResponse Grade(GradeRequest request)
    {
        var validationErrors = validator.Validate(request);
        if (validationErrors.Count > 0)
        {
            throw new InvalidGradeRequestException(validationErrors);
        }

        decimal earnedPoints = 0;
        decimal availablePoints = 0;
        var requiresManualReview = false;
        var outcomes = new List<GradeOutcomeResponse>(request.Questions.Count);

        foreach (var question in request.Questions)
        {
            _ = GradeRequestValidator.TryParsePoints(question.MaxPoints, out var maxPoints);
            availablePoints += maxPoints;

            if (question.Type == "free_text")
            {
                requiresManualReview = true;
                outcomes.Add(new GradeOutcomeResponse
                {
                    QuestionId = question.QuestionId,
                    QuestionType = question.Type,
                    Status = "pending_review",
                    Score = null,
                    MaxScore = Format(maxPoints),
                    IsCorrect = null,
                });
                continue;
            }

            var isCorrect = question.SelectedOptionId is not null
                && question.SelectedOptionId == question.CorrectOptionId;
            var score = isCorrect ? maxPoints : 0m;
            earnedPoints += score;
            outcomes.Add(new GradeOutcomeResponse
            {
                QuestionId = question.QuestionId,
                QuestionType = question.Type,
                Status = "automated",
                Score = Format(score),
                MaxScore = Format(maxPoints),
                IsCorrect = isCorrect,
            });
        }

        return new GradeResponse
        {
            GradingRequestId = request.GradingRequestId,
            AlgorithmVersion = request.AlgorithmVersion,
            RequiresManualReview = requiresManualReview,
            EarnedPoints = Format(earnedPoints),
            AvailablePoints = Format(availablePoints),
            Outcomes = outcomes,
        };
    }

    private static string Format(decimal value) =>
        value.ToString("0.00", CultureInfo.InvariantCulture);
}

public sealed class InvalidGradeRequestException(IReadOnlyList<string> errors) : Exception
{
    public IReadOnlyList<string> Errors { get; } = errors;
}
