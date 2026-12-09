using System.Text.Json;
using LTIDemo.Grading.Api.Application;
using LTIDemo.Grading.Api.Middleware;
using Microsoft.AspNetCore.Mvc;

var builder = WebApplication.CreateBuilder(args);

builder.Logging.ClearProviders();
builder.Logging.AddJsonConsole(options =>
{
    options.IncludeScopes = true;
    options.TimestampFormat = "yyyy-MM-dd'T'HH:mm:ss.fff'Z'";
    options.UseUtcTimestamp = true;
});
builder.WebHost.ConfigureKestrel(options =>
{
    options.Limits.MaxRequestBodySize = GradeRequestValidator.MaximumRequestBytes;
});

builder.Services.Configure<ServiceAuthenticationOptions>(
    builder.Configuration.GetSection("ServiceAuthentication"));
builder.Services.AddSingleton<GradeRequestValidator>();
builder.Services.AddSingleton<IGradingEngine, MultipleChoiceGradingEngine>();
builder.Services.AddControllers(options =>
    {
        options.MaxModelValidationErrors = 32;
    })
    .AddXmlSerializerFormatters()
    .AddJsonOptions(options =>
    {
        options.JsonSerializerOptions.PropertyNamingPolicy = JsonNamingPolicy.CamelCase;
    });
builder.Services.Configure<MvcOptions>(options =>
{
    options.InputFormatters.Insert(0, new SecureXmlGradeRequestInputFormatter());
});
builder.Services.Configure<ApiBehaviorOptions>(options =>
{
    options.InvalidModelStateResponseFactory = context => new BadRequestObjectResult(new ApiProblemDetails
    {
        Type = "https://ltidemo.invalid/problems/invalid-request",
        Title = "The request body is invalid.",
        Status = StatusCodes.Status400BadRequest,
        Code = "invalid_request",
        CorrelationId = context.HttpContext.TraceIdentifier,
    });
});
builder.Services.AddOpenApi();

var requireAuthentication = builder.Configuration.GetValue("ServiceAuthentication:RequireAuthentication", true);
var bearerToken = builder.Configuration["ServiceAuthentication:BearerToken"];
if (builder.Environment.IsProduction() && (!requireAuthentication || string.IsNullOrWhiteSpace(bearerToken)))
{
    throw new InvalidOperationException(
        "Production grading-service authentication must be enabled and configured.");
}

if (requireAuthentication && string.IsNullOrWhiteSpace(bearerToken))
{
    throw new InvalidOperationException(
        "ServiceAuthentication:BearerToken is required when authentication is enabled.");
}

var app = builder.Build();
app.UseMiddleware<CorrelationIdMiddleware>();
app.UseMiddleware<ProblemDetailsMiddleware>();
app.UseMiddleware<BearerTokenAuthenticationMiddleware>();
app.MapControllers();
app.MapGet("/health/live", () => Results.Ok(new { status = "live" }));
app.MapGet("/health/ready", () => Results.Ok(new
{
    status = "ready",
    algorithmVersions = new[] { "multiple-choice-v1" },
}));
app.MapOpenApi();
app.Run();

public partial class Program { }
