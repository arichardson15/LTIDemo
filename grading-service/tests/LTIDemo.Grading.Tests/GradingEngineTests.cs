using LTIDemo.Grading.Api.Application;
using LTIDemo.Grading.Api.Contracts;

namespace LTIDemo.Grading.Tests;

public sealed class GradingEngineTests
{
    private readonly MultipleChoiceGradingEngine _engine = new(new GradeRequestValidator());

    [Fact]
    public void CorrectAndIncorrectAnswersAreScoredWithDecimalPrecision()
    {
        var response = _engine.Grade(new GradeRequest
        {
            GradingRequestId = "submission-42-version-7",
            AlgorithmVersion = "multiple-choice-v1",
            Questions =
            [
                MultipleChoice(1, "1.25", 10, 10),
                MultipleChoice(2, "0.75", 20, 21),
                MultipleChoice(3, "0.50", 30, null),
            ],
        });

        Assert.Equal("1.25", response.EarnedPoints);
        Assert.Equal("2.50", response.AvailablePoints);
        Assert.False(response.RequiresManualReview);
        Assert.Equal(new[] { "1.25", "0.00", "0.00" }, response.Outcomes.Select(outcome => outcome.Score));
    }

    [Fact]
    public void MixedAssessmentIncludesFreeTextInMaximumAndMarksEarnedPointsAsAutomaticOnly()
    {
        var response = _engine.Grade(new GradeRequest
        {
            GradingRequestId = "submission-42-version-7",
            AlgorithmVersion = "multiple-choice-v1",
            Questions =
            [
                MultipleChoice(1, "2.25", 10, 10),
                new GradeQuestionRequest
                {
                    QuestionId = 2,
                    Type = "free_text",
                    MaxPoints = "3.75",
                },
            ],
        });

        Assert.True(response.RequiresManualReview);
        Assert.Equal("2.25", response.EarnedPoints);
        Assert.Equal("6.00", response.AvailablePoints);
        Assert.Null(response.Outcomes[1].Score);
        Assert.Null(response.Outcomes[1].IsCorrect);
        Assert.Equal("pending_review", response.Outcomes[1].Status);
    }

    [Fact]
    public void DuplicateQuestionIdsAndExcessiveQuestionCountsAreRejected()
    {
        var duplicate = new GradeRequest
        {
            GradingRequestId = "duplicate",
            AlgorithmVersion = "multiple-choice-v1",
            Questions = [MultipleChoice(1, "1.00", 1, 1), MultipleChoice(1, "1.00", 2, 2)],
        };
        var tooMany = new GradeRequest
        {
            GradingRequestId = "too-many",
            AlgorithmVersion = "multiple-choice-v1",
            Questions = Enumerable.Range(1, GradeRequestValidator.MaximumQuestionCount + 1)
                .Select(id => MultipleChoice(id, "1.00", id, id))
                .ToList(),
        };

        Assert.Throws<InvalidGradeRequestException>(() => _engine.Grade(duplicate));
        Assert.Throws<InvalidGradeRequestException>(() => _engine.Grade(tooMany));
    }

    private static GradeQuestionRequest MultipleChoice(
        long id,
        string maxPoints,
        long correct,
        long? selected) => new()
        {
            QuestionId = id,
            Type = "multiple_choice",
            MaxPoints = maxPoints,
            CorrectOptionId = correct,
            SelectedOptionId = selected,
        };
}
