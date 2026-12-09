using System.Xml;
using System.Xml.Serialization;
using LTIDemo.Grading.Api.Application;
using LTIDemo.Grading.Api.Contracts;
using Microsoft.AspNetCore.Mvc.Formatters;

namespace LTIDemo.Grading.Api.Middleware;

public sealed class SecureXmlGradeRequestInputFormatter : IInputFormatter
{
    private static readonly XmlSerializer Serializer = new(typeof(GradeRequest));

    public bool CanRead(InputFormatterContext context)
    {
        var contentType = context.HttpContext.Request.ContentType;

        return contentType is not null
            && (contentType.StartsWith("application/xml", StringComparison.OrdinalIgnoreCase)
                || contentType.StartsWith("text/xml", StringComparison.OrdinalIgnoreCase));
    }

    public async Task<InputFormatterResult> ReadAsync(InputFormatterContext context)
    {
        try
        {
            await using var memory = new MemoryStream();
            var buffer = new byte[8192];
            var totalBytes = 0;
            while (true)
            {
                var read = await context.HttpContext.Request.Body.ReadAsync(buffer);
                if (read == 0)
                {
                    break;
                }

                totalBytes += read;
                if (totalBytes > GradeRequestValidator.MaximumRequestBytes)
                {
                    throw new BadHttpRequestException(
                        "The grading request exceeds its size limit.",
                        StatusCodes.Status413PayloadTooLarge);
                }

                await memory.WriteAsync(buffer.AsMemory(0, read));
            }

            memory.Position = 0;
            var settings = new XmlReaderSettings
            {
                DtdProcessing = DtdProcessing.Prohibit,
                XmlResolver = null,
                MaxCharactersInDocument = GradeRequestValidator.MaximumRequestBytes,
                CloseInput = false,
            };
            using var reader = XmlReader.Create(memory, settings);
            var request = Serializer.Deserialize(reader);

            return await InputFormatterResult.SuccessAsync(request);
        }
        catch (Exception exception) when (exception is XmlException or InvalidOperationException)
        {
            context.ModelState.TryAddModelError(
                context.ModelName,
                "The XML request is malformed or contains prohibited constructs.");

            return await InputFormatterResult.FailureAsync();
        }
    }
}
