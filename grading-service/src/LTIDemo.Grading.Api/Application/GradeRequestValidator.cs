using System.Globalization;
using System.Text.RegularExpressions;
using LTIDemo.Grading.Api.Contracts;

namespace LTIDemo.Grading.Api.Application;

public sealed class GradeRequestValidator
{
    public const int MaximumQuestionCount = 100;
    public const int MaximumRequestBytes = 131_072;
    public const int MaximumResponseBytes = 131_072;
    private static readonly Regex DecimalPattern = new(
        @"^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?$",
        RegexOptions.Compiled | RegexOptions.CultureInvariant);

    public IReadOnlyList<string> Validate(GradeRequest? request)
    {
        var errors = new List<string>();
        if (request is null)
        {
            return ["A grading request is required."];
        }

        if (string.IsNullOrWhiteSpace(request.GradingRequestId) || request.GradingRequestId.Length > 128)
        {
            errors.Add("gradingRequestId must contain 1 to 128 characters.");
        }

        if (!string.Equals(request.AlgorithmVersion, "multiple-choice-v1", StringComparison.Ordinal))
        {
            errors.Add("algorithmVersion is not supported.");
        }

        if (request.Questions is null || request.Questions.Count is < 1 or > MaximumQuestionCount)
        {
            errors.Add($"questions must contain between 1 and {MaximumQuestionCount} items.");
            return errors;
        }

        var seenIds = new HashSet<long>();
        foreach (var question in request.Questions)
        {
            if (question is null || question.QuestionId <= 0 || !seenIds.Add(question.QuestionId))
            {
                errors.Add("Each question must have a unique positive questionId.");
                continue;
            }

            if (!TryParsePoints(question.MaxPoints, out _))
            {
                errors.Add($"Question {question.QuestionId} has invalid maxPoints.");
            }

            if (question.Type == "multiple_choice")
            {
                if (question.CorrectOptionId is null or <= 0
                    || question.SelectedOptionId is <= 0)
                {
                    errors.Add($"Question {question.QuestionId} has invalid option identifiers.");
                }
            }
            else if (question.Type == "free_text")
            {
                if (question.CorrectOptionId is not null || question.SelectedOptionId is not null)
                {
                    errors.Add($"Free-text question {question.QuestionId} cannot contain option identifiers.");
                }
            }
            else
            {
                errors.Add($"Question {question.QuestionId} has an unsupported type.");
            }
        }

        return errors;
    }

    internal static bool TryParsePoints(string? value, out decimal points)
    {
        points = 0;
        return value is not null
            && DecimalPattern.IsMatch(value)
            && decimal.TryParse(
                value,
                NumberStyles.AllowDecimalPoint,
                CultureInfo.InvariantCulture,
                out points)
            && points > 0;
    }
}
