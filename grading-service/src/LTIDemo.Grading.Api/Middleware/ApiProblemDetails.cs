namespace LTIDemo.Grading.Api.Middleware;

public sealed class ApiProblemDetails
{
    public string Type { get; init; } = "about:blank";
    public string Title { get; init; } = "The request could not be processed.";
    public int Status { get; init; }
    public string Code { get; init; } = "request_failed";
    public string CorrelationId { get; init; } = string.Empty;
    public IReadOnlyList<string>? Errors { get; init; }
}
