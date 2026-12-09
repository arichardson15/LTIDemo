using System.Text.Json;
using LTIDemo.Grading.Api.Application;

namespace LTIDemo.Grading.Api.Middleware;

public sealed class ProblemDetailsMiddleware(
    RequestDelegate next,
    ILogger<ProblemDetailsMiddleware> logger)
{
    private static readonly JsonSerializerOptions JsonOptions = new(JsonSerializerDefaults.Web);

    public async Task InvokeAsync(HttpContext context)
    {
        try
        {
            if (context.Request.ContentLength > GradeRequestValidator.MaximumRequestBytes)
            {
                await WriteProblem(context, StatusCodes.Status413PayloadTooLarge, "payload_too_large");
                return;
            }

            await next(context);
            if (context.Response.StatusCode >= 400
                && context.Response.ContentLength is null
                && !context.Response.HasStarted)
            {
                var code = context.Response.StatusCode == StatusCodes.Status415UnsupportedMediaType
                    ? "unsupported_media_type"
                    : "request_failed";
                await WriteProblem(context, context.Response.StatusCode, code);
            }
        }
        catch (BadHttpRequestException exception) when (exception.StatusCode == StatusCodes.Status413PayloadTooLarge)
        {
            await WriteProblem(context, StatusCodes.Status413PayloadTooLarge, "payload_too_large");
        }
        catch (Exception exception)
        {
            logger.LogWarning(
                "Grading request failed with {ExceptionType}; correlation_id={CorrelationId}",
                exception.GetType().Name,
                context.TraceIdentifier);
            await WriteProblem(context, StatusCodes.Status400BadRequest, "invalid_request");
        }
    }

    private static async Task WriteProblem(HttpContext context, int status, string code)
    {
        if (context.Response.HasStarted)
        {
            return;
        }

        context.Response.Clear();
        context.Response.StatusCode = status;
        context.Response.ContentType = "application/problem+json";
        await JsonSerializer.SerializeAsync(context.Response.Body, new ApiProblemDetails
        {
            Type = $"https://ltidemo.invalid/problems/{code}",
            Title = status == StatusCodes.Status413PayloadTooLarge
                ? "The request exceeds the configured size limit."
                : "The request could not be processed.",
            Status = status,
            Code = code,
            CorrelationId = context.TraceIdentifier,
        }, JsonOptions);
    }
}
