using System.Text.Json.Serialization;
using System.Xml.Serialization;

namespace LTIDemo.Grading.Api.Contracts;

[XmlRoot("gradeResponse")]
public sealed class GradeResponse
{
    [XmlElement("gradingRequestId")]
    public string GradingRequestId { get; set; } = string.Empty;

    [XmlElement("algorithmVersion")]
    public string AlgorithmVersion { get; set; } = string.Empty;

    [XmlElement("requiresManualReview")]
    public bool RequiresManualReview { get; set; }

    [XmlElement("earnedPoints")]
    public string EarnedPoints { get; set; } = "0.00";

    [XmlElement("availablePoints")]
    public string AvailablePoints { get; set; } = "0.00";

    [XmlArray("outcomes")]
    [XmlArrayItem("outcome")]
    public List<GradeOutcomeResponse> Outcomes { get; set; } = [];
}

public sealed class GradeOutcomeResponse
{
    [XmlElement("questionId")]
    public long QuestionId { get; set; }

    [XmlElement("questionType")]
    public string QuestionType { get; set; } = string.Empty;

    [XmlElement("status")]
    public string Status { get; set; } = string.Empty;

    [XmlElement("score")]
    public string? Score { get; set; }

    [XmlElement("maxScore")]
    public string MaxScore { get; set; } = "0.00";

    [XmlElement("isCorrect")]
    public bool? IsCorrect { get; set; }
}
