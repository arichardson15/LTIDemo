using System.Net;
using System.Net.Http.Headers;
using System.Net.Http.Json;
using System.Text;
using System.Text.Json;
using System.Xml.Serialization;
using LTIDemo.Grading.Api.Contracts;
using Microsoft.AspNetCore.Hosting;
using Microsoft.AspNetCore.Mvc.Testing;
using Microsoft.AspNetCore.TestHost;
using Microsoft.Extensions.Configuration;

namespace LTIDemo.Grading.Tests;

public sealed class ApiContractTests : IClassFixture<GradingApiFactory>
{
    private readonly GradingApiFactory _factory;
    private readonly HttpClient _client;

    public ApiContractTests(GradingApiFactory factory)
    {
        _factory = factory;
        _client = factory.CreateClient();
        _client.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", "test-token");
    }

    [Fact]
    public async Task JsonFixtureIsAcceptedAndEchoesStableGradingRequestId()
    {
        var body = await File.ReadAllTextAsync(FixturePath("grade-request.json"));
        using var request = new HttpRequestMessage(HttpMethod.Post, "/api/v1/grades")
        {
            Content = new StringContent(body, Encoding.UTF8, "application/json"),
        };
        request.Headers.Add("X-Correlation-ID", "d2de71a2-07aa-4ac8-8ff3-5c320768792f");

        using var response = await _client.SendAsync(request);
        Assert.Equal(HttpStatusCode.OK, response.StatusCode);
        Assert.Equal("d2de71a2-07aa-4ac8-8ff3-5c320768792f", response.Headers.GetValues("X-Correlation-ID").Single());
        var grade = await response.Content.ReadFromJsonAsync<GradeResponse>();

        Assert.NotNull(grade);
        Assert.Equal("fixture-submission-version-operation", grade.GradingRequestId);
        Assert.Equal("1.25", grade.EarnedPoints);
        Assert.Equal("3.00", grade.AvailablePoints);
        Assert.True(grade.RequiresManualReview);
        Assert.Equal(2, grade.Outcomes.Count);
    }

    [Fact]
    public async Task XmlFixtureIsAcceptedAndReturnedAsXml()
    {
        var body = await File.ReadAllTextAsync(FixturePath("grade-request.xml"));
        var requestSerializer = new XmlSerializer(typeof(GradeRequest));
        using (var fixtureReader = new StringReader(body))
        {
            Assert.NotNull(requestSerializer.Deserialize(fixtureReader));
        }
        using var request = new HttpRequestMessage(HttpMethod.Post, "/api/v1/grades")
        {
            Content = new StringContent(body, Encoding.UTF8, "application/xml"),
        };
        request.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/xml"));

        using var response = await _client.SendAsync(request);
        Assert.True(response.StatusCode == HttpStatusCode.OK, await response.Content.ReadAsStringAsync());
        Assert.Contains("application/xml", response.Content.Headers.ContentType?.MediaType);
        var xml = await response.Content.ReadAsStringAsync();
        var serializer = new XmlSerializer(typeof(GradeResponse));
        using var reader = new StringReader(xml);
        var grade = (GradeResponse?)serializer.Deserialize(reader);

        Assert.NotNull(grade);
        Assert.Equal("fixture-submission-version-operation", grade.GradingRequestId);
        Assert.Equal("1.25", grade.EarnedPoints);
        Assert.Equal("3.00", grade.AvailablePoints);
        Assert.True(grade.RequiresManualReview);
    }

    [Fact]
    public async Task MissingAndInvalidBearerTokensAreRejected()
    {
        using var unauthenticatedClient = _factory.CreateClient();
        using var request = new HttpRequestMessage(HttpMethod.Post, "/api/v1/grades")
        {
            Content = JsonContent.Create(new GradeRequest()),
        };
        using var response = await unauthenticatedClient.SendAsync(request);
        Assert.Equal(HttpStatusCode.Unauthorized, response.StatusCode);
        var problem = await response.Content.ReadAsStringAsync();
        Assert.Contains("unauthorized", problem);
        Assert.DoesNotContain("test-token", problem);

        using var invalidRequest = new HttpRequestMessage(HttpMethod.Post, "/api/v1/grades")
        {
            Content = JsonContent.Create(new GradeRequest()),
        };
        invalidRequest.Headers.Authorization = new AuthenticationHeaderValue("Bearer", "wrong-token");
        using var invalidResponse = await _client.SendAsync(invalidRequest);
        Assert.Equal(HttpStatusCode.Unauthorized, invalidResponse.StatusCode);
    }

    [Fact]
    public async Task MalformedXmlAndXxePayloadsAreRejectedWithoutResolvingExternalEntities()
    {
        foreach (var xml in new[]
        {
            "<gradeRequest><broken></gradeRequest>",
            """
            <!DOCTYPE gradeRequest [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>
            <gradeRequest><gradingRequestId>&xxe;</gradingRequestId></gradeRequest>
            """,
        })
        {
            using var request = new HttpRequestMessage(HttpMethod.Post, "/api/v1/grades")
            {
                Content = new StringContent(xml, Encoding.UTF8, "application/xml"),
            };
            using var response = await _client.SendAsync(request);
            Assert.Equal(HttpStatusCode.BadRequest, response.StatusCode);
            var problem = await response.Content.ReadAsStringAsync();
            Assert.DoesNotContain("root:", problem);
            Assert.DoesNotContain("/etc/passwd", problem);
        }
    }

    [Fact]
    public async Task OversizedPayloadIsRejected()
    {
        using var request = new HttpRequestMessage(HttpMethod.Post, "/api/v1/grades")
        {
            Content = new StringContent(new string(' ', 140_000), Encoding.UTF8, "application/json"),
        };
        using var response = await _client.SendAsync(request);

        Assert.Equal(HttpStatusCode.RequestEntityTooLarge, response.StatusCode);
        Assert.Contains("payload_too_large", await response.Content.ReadAsStringAsync());
    }

    [Fact]
    public async Task MalformedJsonIsRejectedWithSanitizedError()
    {
        using var request = new HttpRequestMessage(HttpMethod.Post, "/api/v1/grades")
        {
            Content = new StringContent("{", Encoding.UTF8, "application/json"),
        };
        using var response = await _client.SendAsync(request);

        Assert.Equal(HttpStatusCode.BadRequest, response.StatusCode);
        var body = await response.Content.ReadAsStringAsync();
        Assert.Contains("invalid_request", body);
        Assert.DoesNotContain("JsonException", body);
    }

    [Fact]
    public async Task OpenApiAndHealthEndpointsAreAvailableWithoutServiceCredentials()
    {
        using var health = await _client.GetAsync("/health/ready");
        using var openApi = await _client.GetAsync("/openapi/v1.json");

        Assert.Equal(HttpStatusCode.OK, health.StatusCode);
        Assert.Equal(HttpStatusCode.OK, openApi.StatusCode);
    }

    private static string FixturePath(string name) =>
        Path.Combine(AppContext.BaseDirectory, "contracts", "v1", name);
}

public sealed class GradingApiFactory : WebApplicationFactory<Program>
{
    public GradingApiFactory()
    {
        Environment.SetEnvironmentVariable("ServiceAuthentication__RequireAuthentication", "true");
        Environment.SetEnvironmentVariable("ServiceAuthentication__BearerToken", "test-token");
    }

    protected override void ConfigureWebHost(IWebHostBuilder builder)
    {
        builder.UseTestServer();
    }
}
