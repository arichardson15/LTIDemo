using System.Text.Json;
using System.Xml.Serialization;
using LTIDemo.Grading.Api.Application;
using LTIDemo.Grading.Api.Contracts;
using LTIDemo.Grading.Api.Middleware;
using Microsoft.AspNetCore.Mvc;

namespace LTIDemo.Grading.Api.Controllers;

[ApiController]
[Route("api/v1/grades")]
[Consumes("application/json", "application/xml")]
[Produces("application/json", "application/xml")]
public sealed class GradesController(IGradingEngine gradingEngine) : ControllerBase
{
    private static readonly JsonSerializerOptions JsonOptions = new(JsonSerializerDefaults.Web);
    private static readonly XmlSerializer XmlSerializer = new(typeof(GradeResponse));

    [HttpPost]
    [RequestSizeLimit(GradeRequestValidator.MaximumRequestBytes)]
    [ProducesResponseType<GradeResponse>(StatusCodes.Status200OK)]
    [ProducesResponseType<ProblemDetails>(StatusCodes.Status400BadRequest)]
    [ProducesResponseType<ProblemDetails>(StatusCodes.Status401Unauthorized)]
    [ProducesResponseType<ProblemDetails>(StatusCodes.Status413PayloadTooLarge)]
    [ProducesResponseType<ProblemDetails>(StatusCodes.Status415UnsupportedMediaType)]
    [ProducesResponseType<ProblemDetails>(StatusCodes.Status422UnprocessableEntity)]
    public ActionResult<GradeResponse> Grade([FromBody] GradeRequest request)
    {
        try
        {
            var response = gradingEngine.Grade(request);
            if (!FitsResponseLimit(response))
            {
                return StatusCode(StatusCodes.Status500InternalServerError, new ApiProblemDetails
                {
                    Type = "https://ltidemo.invalid/problems/response_too_large",
                    Title = "The grading response exceeds the configured size limit.",
                    Status = StatusCodes.Status500InternalServerError,
                    Code = "response_too_large",
                    CorrelationId = HttpContext.TraceIdentifier,
                });
            }

            return Ok(response);
        }
        catch (InvalidGradeRequestException exception)
        {
            return UnprocessableEntity(new ApiProblemDetails
            {
                Type = "https://ltidemo.invalid/problems/invalid-grading-request",
                Title = "The grading request is invalid.",
                Status = StatusCodes.Status422UnprocessableEntity,
                Code = "invalid_grading_request",
                CorrelationId = HttpContext.TraceIdentifier,
                Errors = exception.Errors,
            });
        }
    }

    private static bool FitsResponseLimit(GradeResponse response)
    {
        if (JsonSerializer.SerializeToUtf8Bytes(response, JsonOptions).Length
            > GradeRequestValidator.MaximumResponseBytes)
        {
            return false;
        }

        using var buffer = new MemoryStream();
        XmlSerializer.Serialize(buffer, response);

        return buffer.Length <= GradeRequestValidator.MaximumResponseBytes;
    }
}
