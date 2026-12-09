using System.Xml.Serialization;

namespace LTIDemo.Grading.Api.Contracts;

[XmlRoot("gradeRequest")]
public sealed class GradeRequest
{
    [XmlElement("gradingRequestId")]
    public string GradingRequestId { get; set; } = string.Empty;

    [XmlElement("algorithmVersion")]
    public string AlgorithmVersion { get; set; } = string.Empty;

    [XmlArray("questions")]
    [XmlArrayItem("question")]
    public List<GradeQuestionRequest> Questions { get; set; } = [];
}

public sealed class GradeQuestionRequest
{
    [XmlElement("questionId")]
    public long QuestionId { get; set; }

    [XmlElement("type")]
    public string Type { get; set; } = string.Empty;

    [XmlElement("maxPoints")]
    public string MaxPoints { get; set; } = string.Empty;

    [XmlElement("correctOptionId")]
    public long? CorrectOptionId { get; set; }

    [XmlElement("selectedOptionId")]
    public long? SelectedOptionId { get; set; }
}
