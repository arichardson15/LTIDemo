using System.Text.RegularExpressions;

namespace LTIDemo.Grading.Api.Middleware;

public sealed partial class CorrelationIdMiddleware(RequestDelegate next)
{
    private const string HeaderName = "X-Correlation-ID";

    public async Task InvokeAsync(HttpContext context)
    {
        var supplied = context.Request.Headers[HeaderName].FirstOrDefault();
        var correlationId = supplied is not null && CorrelationIdPattern().IsMatch(supplied)
            ? supplied
            : Guid.NewGuid().ToString("D");

        context.TraceIdentifier = correlationId;
        context.Response.Headers[HeaderName] = correlationId;
        await next(context);
    }

    [GeneratedRegex(@"^[A-Fa-f0-9-]{36}$", RegexOptions.CultureInvariant)]
    private static partial Regex CorrelationIdPattern();
}
