using LTIDemo.Grading.Api.Contracts;

namespace LTIDemo.Grading.Api.Application;

public interface IGradingEngine
{
    GradeResponse Grade(GradeRequest request);
}
