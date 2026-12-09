using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Microsoft.Extensions.Options;

namespace LTIDemo.Grading.Api.Middleware;

public sealed class BearerTokenAuthenticationMiddleware(
    RequestDelegate next,
    IOptions<ServiceAuthenticationOptions> authenticationOptions)
{
    private static readonly JsonSerializerOptions JsonOptions = new(JsonSerializerDefaults.Web);

    public async Task InvokeAsync(HttpContext context)
    {
        if (!context.Request.Path.StartsWithSegments("/api/v1"))
        {
            await next(context);
            return;
        }

        var options = authenticationOptions.Value;
        if (!options.RequireAuthentication)
        {
            await next(context);
            return;
        }

        var authorization = context.Request.Headers.Authorization.ToString();
        var prefix = "Bearer ";
        var suppliedToken = authorization.StartsWith(prefix, StringComparison.OrdinalIgnoreCase)
            ? authorization[prefix.Length..]
            : string.Empty;
        var suppliedBytes = Encoding.UTF8.GetBytes(suppliedToken);
        var expectedBytes = Encoding.UTF8.GetBytes(options.BearerToken);
        var valid = suppliedBytes.Length == expectedBytes.Length
            && suppliedBytes.Length > 0
            && CryptographicOperations.FixedTimeEquals(suppliedBytes, expectedBytes);

        if (valid)
        {
            await next(context);
            return;
        }

        context.Response.StatusCode = StatusCodes.Status401Unauthorized;
        context.Response.ContentType = "application/problem+json";
        await JsonSerializer.SerializeAsync(context.Response.Body, new ApiProblemDetails
        {
            Type = "https://ltidemo.invalid/problems/unauthorized",
            Title = "Authentication is required.",
            Status = StatusCodes.Status401Unauthorized,
            Code = "unauthorized",
            CorrelationId = context.TraceIdentifier,
        }, JsonOptions);
    }
}

public sealed class ServiceAuthenticationOptions
{
    public bool RequireAuthentication { get; set; } = true;
    public string BearerToken { get; set; } = string.Empty;
}
